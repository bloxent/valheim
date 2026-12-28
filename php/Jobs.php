<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Makes jobs, one at a time for a server, and lets them run. */
final class Jobs
{
    /**
     * With the server off a change of settings happens at once, in this request. Everything else goes to the queue.
     *
     * @param array<string, mixed> $data do, rights, about, off (false: the server may go on running)
     */
    public static function begin(Server $server, ?User $user, string $kind, array $data): Job
    {
        $job = Refused::locked('valheim:job:'.$server->id, 60, 5, function () use ($server, $user, $kind, $data): Job {
            self::free($server);
            $state = (new Console($server))->state();
            // What is sent to a server that is coming up or going down is lost.
            throw_if(in_array($state, ['starting', 'stopping'], true), new Refused('moving'));
            // An empty restart of a server that is off is a start, which the panel does itself.
            throw_if($state === 'offline' && ($data['do'] ?? []) === [], new Refused('offline'));
            $off = $data['off'] ?? true;

            return Job::query()->create([
                'server_id' => $server->id, 'user_id' => $user?->id, 'kind' => $kind, 'status' => 'running', 'step' => $state === 'offline' || ! $off ? 'act' : (($data['do'][0]['type'] ?? '') === 'fetch' ? 'fetch' : 'stop'),
                'data' => $data + ['start' => $state !== 'offline' && $off],
            ]);
        });
        // Outside the lock: whoever comes meanwhile hears at once that something is being done.
        self::go($job);

        return $job->refresh();
    }

    /** Nothing is at work on the files, and nothing lies about half done. */
    public static function free(Server $server): void
    {
        throw_if(Job::running($server) !== null, new Refused('working'));
        $half = Job::half($server);
        throw_if($half !== null && ! app(Steps::class)->mend($half), new Refused('half', 502));
    }

    private static function go(Job $job): void
    {
        $many = array_diff(array_column($job->data['do'] ?? [], 'type'), ['settings']) !== [];
        if ($many || $job->step !== 'act' || ($job->data['off'] ?? true) === false) {
            Work::next($job, 0);

            return;
        }
        // Nothing to wait for: here and now.
        $lock = Cache::lock('valheim:work:'.$job->id, 60);
        if (! $lock->get()) {
            return;
        }
        $wait = 0;
        try {
            for ($turn = 0; $turn < 5 && $job->status === 'running' && $wait === 0; $turn++) {
                $wait = app(Steps::class)->run($job);
            }
            $job->tick++;
            $job->save();
        } finally {
            $lock->release();
        }
        if ($job->status === 'running') {
            Work::next($job, $wait);
        }
    }

    /** Asked before anything runs: did a piece of work lose its worker, or does one still have to go back? */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => self::lost()->exists() || self::halves()->exists(), false, false);
    }

    /** @return Builder<Job> */
    private static function lost(): Builder
    {
        return Job::query()->where('status', 'running')->where('updated_at', '<', now()->subMinutes(3));
    }

    /** Looked at every few minutes for a week. @return Builder<Job> */
    private static function halves(): Builder
    {
        return Job::query()->where(['status' => 'failed', 'note' => 'half'])->where('updated_at', '<', now()->subMinutes(3))->where('created_at', '>', now()->subWeek());
    }

    /** Carries on a job whose step got lost when the worker was restarted, and walks the ways back that broke off. */
    public static function tick(): void
    {
        foreach (self::lost()->get() as $job) {
            $job->tick++;
            $job->updated_at = now();
            $job->save();
            Work::next($job, 0);
        }
        $until = time() + 30;
        foreach (self::halves()->limit(20)->get() as $job) {
            $server = $job->server();
            if (time() < $until && ($server === null || ! Round::leftOut($server->node_id))) {
                rescue(fn () => $server === null ? app(Steps::class)->mend($job) : Refused::locked('valheim:job:'.$server->id, 60, 0, fn () => self::free($server)), report: false);
            }
        }
    }
}
