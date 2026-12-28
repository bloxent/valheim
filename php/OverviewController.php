<?php

declare(strict_types=1);

namespace Valheim;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;

final class OverviewController extends Controller
{
    use Guards;

    public function here(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(['fits' => Place::fits($server)]);
    }

    public function overview(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'view');
        $user = $request->user();
        $now = (new Console($server))->now();
        $sheet = new Sheet($place);
        $story = rescue(fn (): array => Story::look($server, $now), fn (): array => Story::known($server), false);
        $off = $now['state'] === 'offline';
        $reads = $user->can('file.read', $server) && $user->can('file.read-content', $server);
        $problems = Checks::find($place, $sheet, $now['state'], $story, $reads);
        self::waiting($server, $now) && $problems[] = ['word' => 'waiting', 'level' => 'note', 'about' => (object) [], 'to' => null];

        return new JsonResponse(['state' => $now['state'], 'up' => $now['up'], 'memory' => ['now' => $now['memory'], 'limit' => (int) $server->memory], 'job' => self::job($server), 'next' => Plan::of($server)->next_at,
            'address' => $server->allocation === null ? null : ($server->allocation->ip_alias ?: $server->allocation->ip).':'.$server->allocation->port, 'name' => $sheet->raw('name'), 'world' => $story['world'] ?? $sheet->world(),
            'crossplay' => $sheet->on('crossplay'), 'public' => $sheet->on('public'), 'count' => $off ? null : Story::count($story), 'names' => $user->can('ext.valheim.players', $server) ? array_map(strval(...), array_keys($story['on'])) : [],
            'version' => $story['version'], 'code' => $story['code'], 'day' => $story['day'], 'saved' => $story['saved'], 'ready' => $story['ready'], 'reads' => $reads,
            'problems' => array_map(fn (array $one): array => ['about' => (object) $one['about']] + $one, $problems)]);
    }

    /** Whether something was changed after the start: then the game still plays as it was told before. @param array{state: string, up: int, memory: int} $now */
    private static function waiting(Server $server, array $now): bool
    {
        $start = CarbonImmutable::createFromTimestamp(time() - $now['up'] + 5);

        return $now['state'] === 'running' && $now['up'] > 0 && (Past::query()->where('server_id', $server->id)->where('created_at', '>', $start)->exists()
            || ServerVariable::query()->where('server_id', $server->id)->where('updated_at', '>', $start)->exists());
    }

    /** @return array<string, mixed>|null */
    private static function job(Server $server): ?array
    {
        // The one at work, or the last one of the last hour, so that nobody misses how it ended.
        return (Job::running($server) ?? Job::query()->where('server_id', $server->id)->whereIn('status', ['done', 'failed'])->where('updated_at', '>', now()->subHour())->latest('updated_at')->latest('id')->first())?->shown();
    }

    /** Asked every few seconds while something happens: only our own table. */
    public function now(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return new JsonResponse(['job' => self::job($server)]);
    }

    public function restart(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'restart', ...self::POWER);
        $copy = (bool) ($request->validate(['copy' => ['nullable', 'boolean']])['copy'] ?? false);
        // A copy is a copy, also when it comes with a restart.
        $files = $copy ? ['ext.valheim.worlds', ...self::FILES] : [];

        return $this->change($request, $server, 'restart', 'restart', $copy ? [['type' => 'copy', 'why' => 'plan']] : [], [], $files);
    }
}
