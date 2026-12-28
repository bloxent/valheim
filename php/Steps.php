<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Support\Facades\Auth;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Throwable;

/** fetch, stop, act, start. Every step can run again without harm. */
final class Steps
{
    private const int STOP = 600;

    private const int AWAY = 1800;

    private Server $server;

    private Place $place;

    private Console $console;

    public function __construct(private readonly SendsServerPower $power) {}

    /** @return int seconds to wait before the next step */
    public function run(Job $job): int
    {
        if (! $this->prepare($job)) {
            return 0;
        }

        return $this->as($job, function () use ($job): int {
            try {
                throw_if($this->server->isSuspended() || $this->server->transfer !== null || $this->server->status !== null, new Refused('busy'));
                throw_unless(Allowed::open($this->server), new Refused('closed'));
                // The second look only reads: what is written stays written, whoever may do what by then.
                if (in_array($job->step, ['fetch', 'stop', 'act'], true) && ! isset($job->data['check'])) {
                    throw_unless(self::may($job, $this->server), new Refused('rights'));
                }
                $wait = $this->{$job->step}($job);
                $this->remember($job, ['away' => null]);

                return $wait;
            } catch (Refused $problem) {
                $this->fail($job, $problem->getMessage(), $problem->about);
            } catch (DaemonConnectionException $problem) {
                if (ServerFiles::full($problem)) {
                    $this->fail($job, 'full');

                    return 0;
                }
                $since = $job->data['away'] ?? time();
                $this->remember($job, ['away' => $since]);
                if (time() - $since < self::AWAY) {
                    return 20;
                }
                $this->fail($job, 'node');
            } catch (Throwable $problem) {
                report($problem);
                $this->fail($job, 'trouble');
            }

            return 0;
        });
    }

    /** In the worker nobody is signed in: the log names who asked. In a request the person who is there stays. */
    private function as(Job $job, \Closure $work): mixed
    {
        $user = $job->user();
        $borrowed = ! Auth::check() && $user !== null;
        $borrowed && Auth::setUser($user);
        try {
            return $work();
        } finally {
            $borrowed && Auth::forgetGuards();
        }
    }

    /** Whether the person in whose name it runs may still do all it does. */
    private static function may(Job $job, Server $server): bool
    {
        $user = $job->user();

        return array_all($job->data['rights'] ?? [], fn (string $right): bool => $user !== null && $user->can($right, $server));
    }

    private function prepare(Job $job): bool
    {
        $server = $job->server();
        // Gone, or another game by now: there is nothing left to do here.
        if ($server === null || ! Place::fits($server)) {
            $job->status = 'failed';
            $job->note = 'gone';
            $job->save();

            return false;
        }
        $this->server = $server;
        $this->place = Place::of($server);
        $this->console = new Console($server);

        return true;
    }

    /** The work on it died three times: it is not given out again. */
    public function abandon(Job $job): void
    {
        if ($this->prepare($job)) {
            $job->data = array_diff_key($job->data, ['tried' => 0]);
            $this->as($job, fn () => $this->fail($job, 'trouble'));
        }
    }

    /** The way back broke off too. As soon as the node is there again, everything goes where it was, before anything else may happen. */
    public function mend(Job $job): bool
    {
        if (! $this->prepare($job)) {
            return true;
        }

        return $this->as($job, function () use ($job): bool {
            try {
                if ($this->back($job) && ($job->data['stopped'] ?? false) && $this->console->state() === 'offline') {
                    $this->power->send($this->server, 'start');
                }
                $job->note = 'node';
                $job->save();
                rescue(fn () => new Tasks($this->place, $job, fn (): null => null)->clear(), report: false);

                return true;
            } catch (Throwable) {
                $job->touch();

                return false;
            }
        });
    }

    /** What comes from elsewhere is there before the game is stopped. */
    private function fetch(Job $job): int
    {
        $at = (int) ($job->data['i'] ?? 0);
        $do = $job->data['do'][$at] ?? null;
        if (($do['type'] ?? '') !== 'fetch') {
            return $this->to($job, 'stop');
        }
        $wait = $this->task($job, $do);
        if ($wait === null) {
            $this->remember($job, ['i' => $at + 1, 's' => null]);
        }

        return $wait ?? 0;
    }

    /** @param array<string, mixed> $do */
    private function task(Job $job, array $do): ?int
    {
        return new Tasks($this->place, $job, fn (array $state): mixed => $this->remember($job, ['s' => $state]))->{$do['type']}($do);
    }

    private function stop(Job $job): int
    {
        if ($this->console->state() === 'offline') {
            return $this->to($job, 'act');
        }
        if (! isset($job->data['stopping'])) {
            $this->power->send($this->server, 'stop');
            $this->remember($job, ['stopping' => time()]);

            return 3;
        }
        // Never a kill: the game saves the world while it stops, and one half written is lost.
        throw_if(time() - $job->data['stopping'] > self::STOP, new Refused('stubborn'));

        return 3;
    }

    private function act(Job $job): int
    {
        $off = $job->data['off'] ?? true;
        // Files the game has open are only changed while it is off.
        throw_if($off && $this->console->state() !== 'offline', new Refused('running'));
        // The second look after writing while off: nothing is written again, a newer change may be there by now.
        if (isset($job->data['check'])) {
            return $this->end($job, 'done');
        }
        $all = $job->data['do'] ?? [];
        for ($at = (int) ($job->data['i'] ?? 0); $at < count($all); $at++) {
            $do = $all[$at];
            $wait = $this->task($job, $do);
            if ($wait !== null) {
                return $wait;
            }
            $this->remember($job, ['i' => $at + 1, 's' => null]);
            // Many mods in one go: each in a step of its own, so that no worker is held for long.
            if ($at + 1 < count($all) && $do['type'] !== 'settings') {
                return 0;
            }
        }
        // A server that was just told to start still says "off" for some seconds, and then it may have read the command of before.
        // So it is looked at once more, a little later.
        if ($off && ! ($job->data['start'] ?? false) && array_any($all, fn (array $one): bool => isset($one['sealed']))) {
            $this->remember($job, ['check' => time()]);

            return 8;
        }

        return ($job->data['start'] ?? false) ? $this->to($job, 'start') : $this->end($job, 'done');
    }

    private function start(Job $job): int
    {
        if (! isset($job->data['starting'])) {
            $this->power->send($this->server, 'start');
            $this->remember($job, ['starting' => time()]);

            return 3;
        }
        // A busy node says "offline" for a while after it was told to start. Until it moves, nothing else may take the server for one that is off.
        if (time() - $job->data['starting'] < 60 && rescue(fn (): string => $this->console->state(), 'offline', false) === 'offline') {
            return 3;
        }

        return $this->end($job, 'done');
    }

    private function to(Job $job, string $step): int
    {
        $job->step = $step;
        $job->save();

        return 0;
    }

    private function end(Job $job, string $status, ?string $note = null): int
    {
        $job->status = $status;
        $job->note = $note;
        $job->save();
        if ($status === 'done') {
            Activity::event("server:valheim.{$job->kind}")->subject($this->server)->property(['name' => (string) ($job->data['about']['name'] ?? '')])->log();
        }

        return 0;
    }

    /** What was put aside comes back. False: there was nothing to bring back. */
    private function back(Job $job): bool
    {
        if (isset($job->data['s']['swap'])) {
            new Tasks($this->place, $job, fn (): null => null)->undo($job->data['s']);
        }

        return true;
    }

    /** What was stopped for this is started again. @param array<string, string|int> $about */
    private function fail(Job $job, string $why, array $about = []): void
    {
        // Only the second look went wrong: everything is written.
        if (isset($job->data['check'])) {
            $this->end($job, 'done', 'unsure');

            return;
        }
        $stopped = isset($job->data['stopping']) && ($job->data['start'] ?? false) && $job->step !== 'start';
        try {
            $this->back($job);
            if ($stopped) {
                rescue(fn () => $this->console->state() === 'offline' && $this->power->send($this->server, 'start'));
            }
        } catch (Throwable $problem) {
            report($problem);
            // With half a world the game would make a new one over it: it stays off until the rest is back.
            $why = 'half';
            $this->remember($job, ['stopped' => $stopped]);
        }
        $about === [] || $job->data = ['with' => $about] + $job->data;
        $job->status = 'failed';
        $job->note = $why;
        $job->save();
        $why === 'half' || rescue(fn () => new Tasks($this->place, $job, fn (): null => null)->clear(), report: false);
        Activity::event("server:valheim.failed_{$job->kind}")->subject($this->server)->property(['name' => (string) ($job->data['about']['name'] ?? '')])->log();
        $job->kind === 'planned' && Say::event('restart_failed', $this->server);
    }

    private function remember(Job $job, array $more): void
    {
        $data = array_filter($more + $job->data, fn (mixed $value): bool => $value !== null);
        if ($data !== $job->data) {
            $job->data = $data;
            $job->save();
        }
    }
}
