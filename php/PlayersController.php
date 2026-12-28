<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class PlayersController extends Controller
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'players');
        $user = $request->user();
        $now = (new Console($server))->now();
        $story = rescue(fn (): array => Story::look($server, $now), fn (): array => Story::known($server), false);
        $people = $story['people'];
        uasort($people, fn (array $one, array $other): int => ($other['last'] ?? 0) <=> ($one['last'] ?? 0));
        $reads = $user->can('file.read', $server) && $user->can('file.read-content', $server);
        $lists = [];
        foreach ($reads ? array_keys(People::FILES) : [] as $list) {
            $one = new People($place, $list);
            $lists[$list] = ['ids' => $one->all(), 'mark' => $one->mark, 'before' => array_slice(Keep::all($place->files, People::copies($list)), 0, 1)];
        }

        return new JsonResponse(['state' => $now['state'], 'count' => $now['state'] === 'offline' ? null : Story::count($story), 'reads' => $reads, 'lists' => (object) $lists, 'keeps' => Plan::of($server)->keeps,
            'on' => array_map(fn (string|int $name, array $one): array => ['name' => (string) $name, 'id' => $one['id'], 'since' => $one['since']], array_keys($story['on']), $story['on']),
            'people' => array_map(fn (string|int $id, array $one): array => ['id' => (string) $id] + $one, array_keys($people), $people), 'refused' => $story['refused'],
            'loader' => $reads && rescue(fn (): bool => new Mods($place)->loader()['there'], false, false)]);
    }

    public function act(Request $request, Server $server): JsonResponse
    {
        $list = $request->input('list');
        abort_unless(is_string($list) && isset(People::FILES[$list]), 422);
        $place = $this->may($request, $server, $list === 'admin' ? 'admins' : 'players', ...self::WRITE);
        $data = $request->validate(['act' => ['required', 'in:add,drop'], 'id' => ['required', 'string', 'max:90', 'regex:'.People::ID], 'name' => ['nullable', 'string', 'max:100']]);
        $name = Say::clean((string) ($data['name'] ?? ''));
        // The file is read again under the lock and only this one line is changed, so two people at once lose nothing.
        $changed = $this->alone($server, function () use ($place, $list, $data): bool {
            Keep::mend($place->files, $place->home().'/'.People::FILES[$list], People::copies($list));
            $people = new People($place, $list);
            $changed = $data['act'] === 'add' ? $people->add($data['id']) : $people->drop($data['id']);
            $changed && $people->save();

            return $changed;
        });
        $data['act'] === 'add' && Story::call($server, $data['id'], $name);
        $changed && $this->log($server, "{$list}_{$data['act']}", ['name' => $name ?: (Story::known($server)['people'][$data['id']]['name'] ?? $data['id']), 'id' => $data['id']]);

        return new JsonResponse(['ok' => true, 'changed' => $changed]);
    }

    /** A list as it was before its last change. */
    public function undo(Request $request, Server $server): JsonResponse
    {
        $list = $request->input('list');
        abort_unless(is_string($list) && isset(People::FILES[$list]), 422);
        $place = $this->may($request, $server, $list === 'admin' ? 'admins' : 'players', ...self::WRITE);
        $data = $request->validate(['id' => ['required', 'string', 'max:40'], 'mark' => ['required', 'string', 'max:40']]);
        $this->alone($server, function () use ($place, $list, $data): void {
            // Somebody in the game may have changed it since the page was read.
            throw_unless(new People($place, $list)->mark === $data['mark'], new Refused('changed'));
            new People($place, $list, Keep::text($place->files, People::copies($list), $data['id']))->save();
        });
        $this->log($server, "{$list}_back");

        return new JsonResponse(['ok' => true]);
    }

    /** Reads the log every minute, also when nobody has the page open. */
    public function keep(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'players');
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        Plan::of($server)->fill(['keeps' => $on, 'keeper_id' => $on ? $request->user()->id : null])->save();
        $this->log($server, $on ? 'keep' : 'keep_off');

        return new JsonResponse(['ok' => true]);
    }

    /** Forgets every name that was read. */
    public function forget(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'players');
        Seen::query()->whereKey($server->id)->delete();
        $this->log($server, 'people_forgot');

        return new JsonResponse(['ok' => true]);
    }
}
