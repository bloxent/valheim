<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Activity\ActivityLogService;

/** What every route needs: is this our game, may this person do it, one change at a time, a line in the activity log. */
trait Guards
{
    private const array READ = ['file.read', 'file.read-content'];

    private const array WRITE = ['file.read', 'file.read-content', 'file.create', 'file.update'];

    private const array FILES = ['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive'];

    private const array POWER = ['control.stop', 'control.start'];

    private function may(Request $request, Server $server, string $ours, string ...$panel): Place
    {
        // Plans refuses the addresses of a closed extension by itself; this is asked once more, so that nothing here hangs on it alone.
        abort_unless(Allowed::open($server), 403);
        self::all($request, $server, ["ext.valheim.$ours", ...$panel]);

        return Place::of($server);
    }

    /** @param list<string> $rights */
    private static function all(Request $request, Server $server, array $rights): void
    {
        foreach ($rights as $right) {
            abort_unless($request->user()->can($right, $server), 403);
        }
    }

    /** @param array<string, mixed> $about */
    private function log(Server $server, string $what, array $about = []): void
    {
        app(ActivityLogService::class)->event("server:valheim.$what")->subject($server)->property($about)->log();
    }

    /** One change to a server at a time, and none while a job is at work on it. */
    private function alone(Server $server, \Closure $work): mixed
    {
        return Refused::locked('valheim:job:'.$server->id, 60, 5, function () use ($server, $work): mixed {
            Jobs::free($server);

            return $work();
        });
    }

    /**
     * Something that needs the game to be off. A server that is off is changed right away; one that runs is stopped, changed and started, if the
     * person said so.
     *
     * @param  list<array<string, mixed>>  $do
     * @param  array<string, mixed>  $about
     * @param  list<string>  $rights  of the panel
     */
    private function change(Request $request, Server $server, string $ours, string $kind, array $do, array $about, array $rights): JsonResponse
    {
        $running = (new Console($server))->state() !== 'offline';
        // Who may not is told so before anything of what was sent is looked at.
        $rights = ["ext.valheim.$ours", ...$rights, ...($running ? self::POWER : [])];
        self::all($request, $server, $rights);
        throw_if($running && $request->input('restart') !== true, new Refused('restart_needed'));

        return self::said(Jobs::begin($server, $request->user(), $kind, ['do' => $do, 'rights' => $rights, 'about' => $about]));
    }

    /**
     * Something beside the game, which may go on running.
     *
     * @param  list<array<string, mixed>>  $do
     * @param  array<string, mixed>  $about
     * @param  list<string>  $rights
     */
    private function beside(Request $request, Server $server, string $ours, string $kind, array $do, array $about, array $rights): JsonResponse
    {
        return self::said(Jobs::begin($server, $request->user(), $kind, ['off' => false, 'do' => $do, 'rights' => ["ext.valheim.$ours", ...$rights], 'about' => $about]));
    }

    private static function said(Job $job): JsonResponse
    {
        // Done in this request and it did not work: said at once.
        throw_if($job->status === 'failed', new Refused($job->note ?? 'trouble', 409, (array) ($job->data['with'] ?? [])));

        return new JsonResponse(['job' => $job->shown()]);
    }
}
