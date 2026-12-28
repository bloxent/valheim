<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class SettingsController extends Controller
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'settings', 'startup.read');
        $sheet = new Sheet($place);

        return new JsonResponse(['state' => (new Console($server))->state(), 'rows' => $sheet->rows($request->user()), 'mark' => $sheet->mark, 'before' => Past::of($server)]);
    }

    public function save(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'settings', 'startup.read', 'startup.update');
        $sheet = new Sheet($place);
        $sent = $request->input('values');
        throw_unless(is_array($sent) && $sent !== [] && count($sent) <= 50, new Refused('value', 422));
        // The page was read before somebody else changed something: what they did is looked at first.
        throw_unless($request->input('mark') === $sheet->mark, new Refused('changed'));
        $raws = [];
        foreach ($sent as $id => $value) {
            $raws[(string) $id] = $sheet->turn((string) $id, $value);
        }

        return $this->put($request, $server, $sheet, $raws);
    }

    /** The settings as they were before one of the last changes. */
    public function back(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'settings', 'startup.read', 'startup.update');
        $id = (int) $request->validate(['id' => ['required', 'integer', 'min:1']])['id'];
        $past = Past::query()->where('server_id', $server->id)->find($id) ?? throw new Refused('gone', 404);
        $sheet = new Sheet($place);
        $raws = $sheet->back($past, $request->user());
        if ($request->boolean('look')) {
            return new JsonResponse(['changes' => (object) $sheet->display($raws)]);
        }
        throw_if($raws === [], new Refused('nothing'));

        return $this->put($request, $server, $sheet, $raws);
    }

    /** @param array<string, string> $raws */
    private function put(Request $request, Server $server, Sheet $sheet, array $raws): JsonResponse
    {
        // Everything is tried before anything is stopped.
        $sheet->plan($raws, $request->user());
        $about = ['name' => Sheet::names($raws), 'count' => count($raws)];
        // The game is told when it starts, so the command can be changed at any time.
        if ($request->input('later') === true && (new Console($server))->state() !== 'offline') {
            $this->alone($server, function () use ($server, $sheet, $raws, $request): void {
                // Read again now that nobody else writes: somebody may have been faster since the first look.
                $now = Sheet::now(Place::of($server));
                throw_unless($now->mark === $sheet->mark, new Refused('changed'));
                $now->write($raws, $request->user());
            });
            $this->log($server, 'settings_later', $about);

            return new JsonResponse(['job' => null]);
        }

        return $this->change($request, $server, 'settings', 'settings', [$sheet->task($raws)], $about, ['startup.read', 'startup.update']);
    }
}
