<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class ModsController extends Controller
{
    use Guards, Hands;

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::READ);
        $mods = new Mods($place);

        return new JsonResponse(['state' => (new Console($server))->state(), 'open' => $this->allowed($server), 'loads' => $place->command->loads(), 'loader' => $mods->loader(), 'mods' => $mods->all(), 'gone' => $mods->gone(), 'arrivals' => $mods->arrivals(),
            'configs' => $mods->configs(), 'folder' => Mods::ARRIVALS]);
    }

    private function allowed(Server $server): bool
    {
        return Allowed::limit($server, 'mods', true) !== false;
    }

    /** Everything that brings more mods. */
    private function more(Request $request, Server $server): Place
    {
        $place = $this->may($request, $server, 'mods', ...self::FILES);
        throw_unless($this->allowed($server), new Refused('plan', 403));

        return $place;
    }

    /** On or off. @return list<array{string, string}> */
    private static function moves(Mods $mods, string $id, callable $to): array
    {
        [$state, $name] = Mods::parts($id);
        $homes = $mods->homes($state, $name);
        throw_if($homes === [], new Refused('gone', 404));

        return array_map(fn (string $home): array => [Mods::base($state)."/$home/$name", $to($home, $name)], $homes);
    }

    public function turn(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::WRITE);
        $ids = $request->validate(['ids' => ['required', 'array', 'list', 'min:1', 'max:200'], 'ids.*' => ['string', 'distinct', 'max:170']])['ids'];
        $mods = new Mods($place);
        $moves = [];
        foreach ($ids as $id) {
            $on = Mods::parts($id)[0] === 'on';
            // Without more mods allowed, only fewer of them.
            throw_if(! $on && ! $this->allowed($server), new Refused('plan', 403));
            $moves = [...$moves, ...self::moves($mods, $id, fn (string $home, string $name): string => Mods::base($on ? 'off' : 'on')."/$home/$name")];
        }

        return $this->change($request, $server, 'mods', 'mods', [['type' => 'shift', 'in' => $moves]], ['name' => implode(', ', array_map(fn (string $id): string => Mods::parts($id)[1], array_slice($ids, 0, 5))), 'count' => count($ids)], self::WRITE);
    }

    public function search(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods');
        $data = $request->validate(['words' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'between:1,200'], 'order' => ['nullable', 'in:popular,updated,new']]);

        return new JsonResponse(Store::search(trim((string) ($data['words'] ?? '')), (int) ($data['page'] ?? 1), $data['order'] ?? 'popular'));
    }

    /** What an installation would bring, and which versions there are. */
    public function plan(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::READ);
        [$owner, $name, $version] = self::which($request);
        $about = Store::about($owner, $name);

        return new JsonResponse(['about' => $about, 'versions' => Store::versions($owner, $name), 'items' => self::missing(new Mods($place), $owner, $name, $version)]);
    }

    /** @return array{string, string, ?string} */
    private static function which(Request $request): array
    {
        $data = $request->validate(['owner' => ['required', 'string', 'regex:'.Store::WORD], 'name' => ['required', 'string', 'regex:'.Store::WORD], 'version' => ['nullable', 'string', 'regex:'.Store::VERSION]]);

        return [$data['owner'], $data['name'], $data['version'] ?? null];
    }

    /**
     * The mod and all it needs, each with what is there already. "act": new, update, or stays.
     *
     * @return list<array<string, mixed>>
     */
    private static function missing(Mods $mods, string $owner, string $name, ?string $version): array
    {
        $have = array_column($mods->all(), null, 'folder');
        $loader = $mods->loader();
        $items = Store::tree($owner, $name, $version);
        // A mod says itself that it needs the loader; one that forgot to needs it all the same.
        if ("$owner-$name" !== Store::LOADER && ! $loader['there'] && ! array_any($items, fn (array $one): bool => "{$one['owner']}-{$one['name']}" === Store::LOADER)) {
            $items = [...Store::tree(...[...explode('-', Store::LOADER), null]), ...$items];
        }

        return array_map(function (array $one) use ($have, $loader, $owner, $name): array {
            $full = "{$one['owner']}-{$one['name']}";
            $is = $full === Store::LOADER;
            $there = $is ? $loader['there'] : isset($have[$full]);
            $now = $is ? $loader['version'] : $have[$full]['version'] ?? null;
            $asked = $full === "$owner-$name";
            // What is only needed is replaced when it is older than the one the mod wants; what was asked for always.
            $act = ! $there ? 'new' : ($asked || ($now !== null && version_compare($now, $one['version']) < 0) ? 'update' : 'stays');

            return $one + ['loader' => $is, 'now' => $now, 'act' => $act];
        }, $items);
    }

    public function install(Request $request, Server $server): JsonResponse
    {
        $place = $this->more($request, $server);
        [$owner, $name, $version] = self::which($request);
        $items = array_filter(self::missing(new Mods($place), $owner, $name, $version), fn (array $one): bool => $one['act'] !== 'stays');
        $do = $fetch = [];
        foreach ($items as $one) {
            $file = "{$one['owner']}-{$one['name']}-{$one['version']}.zip";
            $fetch[] = ['type' => 'fetch', 'owner' => $one['owner'], 'name' => $one['name'], 'version' => $one['version'], 'file' => $file];
            $do[] = ['type' => 'place', 'file' => $file, 'folder' => "{$one['owner']}-{$one['name']}", 'loader' => $one['loader'], 'replace' => $one['act'] === 'update',
                'about' => ['owner' => $one['owner'], 'name' => $one['name'], 'version' => $one['version'], 'sides' => $one['sides']]];
        }

        // All is fetched before the game is stopped: a slow line keeps nobody waiting, and one that breaks changes nothing.
        return $this->bring($request, $server, [...$fetch, ...$do], str_replace('_', ' ', $name));
    }

    /** @param list<array<string, mixed>> $do */
    private function bring(Request $request, Server $server, array $do, string $name): JsonResponse
    {
        $replaces = array_any($do, fn (array $one): bool => $one['replace'] ?? false);

        // Files the game has open are only exchanged while it is off. New ones beside them wait for the next start.
        return $replaces ? $this->change($request, $server, 'mods', 'install', $do, ['name' => $name], self::FILES) : $this->beside($request, $server, 'mods', 'install', $do, ['name' => $name], self::FILES);
    }

    public function upload(Request $request, Server $server): JsonResponse
    {
        $this->more($request, $server);

        return new JsonResponse($this->uploading($request, $server, Mods::ARRIVALS));
    }

    /** Puts an archive that has arrived in place. */
    public function take(Request $request, Server $server): JsonResponse
    {
        $place = $this->more($request, $server);
        $data = $request->validate(['file' => ['required', 'string', 'max:220'], 'replace' => ['nullable', 'boolean']]);
        $file = $data['file'];
        throw_unless(Mods::archive($file) && $place->files->has(Mods::ARRIVALS."/$file"), new Refused('gone', 404));
        $base = substr($file, 0, -4);
        // The names Thunderstore gives its archives say what is in them. Browsers add " (1)" to a second one.
        $known = Store::named((string) preg_replace('/ ?\(\d+\)$/D', '', $base));
        $folder = $known !== null ? "$known[0]-$known[1]" : trim((string) preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $base), '._');
        throw_unless(Mods::named($folder), new Refused('no_mod', 422));
        $loader = $folder === Store::LOADER;
        $mods = new Mods($place);
        $there = $loader ? $mods->loader()['there'] : $mods->homes('on', $folder) !== [] || $mods->homes('off', $folder) !== [];
        $replace = (bool) ($data['replace'] ?? false);
        throw_if($there && ! $replace, new Refused('there', 409, ['name' => $folder]));
        $about = $known === null ? null : ['owner' => $known[0], 'name' => $known[1], 'version' => $known[2], 'sides' => null];

        return $this->bring($request, $server, [['type' => 'place', 'file' => $file, 'folder' => $folder, 'loader' => $loader, 'replace' => $there, 'about' => $about]], $folder);
    }

    /** Which of the mods here have a newer version at Thunderstore. */
    public function news(Request $request, Server $server): JsonResponse
    {
        $mods = new Mods($this->may($request, $server, 'mods', ...self::READ));
        $end = microtime(true) + 40;
        [$news, $missed] = [[], 0];
        $all = array_map(fn (array $one): array => [$one['id'], $one['folder'], $one['version']], $mods->all());
        $loader = $mods->loader();
        $loader['version'] === null || $all[] = ['loader', Store::LOADER, $loader['version']];
        foreach ($all as [$id, $folder, $version]) {
            $known = Store::named($folder);
            if ($known === null || $version === null) {
                continue;
            }
            if (microtime(true) > $end) {
                $missed++;

                continue;
            }
            try {
                $about = Store::about($known[0], $known[1]);
                (version_compare($version, $about['version']) < 0 || $about['old']) && $news[] = ['id' => $id, 'owner' => $known[0], 'name' => $known[1], 'version' => $about['version'], 'newer' => version_compare($version, $about['version']) < 0, 'old' => $about['old']];
            } catch (Refused) {
                $missed++;
            }
        }

        return new JsonResponse(['news' => $news, 'missed' => $missed]);
    }

    /** Deleted with a way back. */
    public function drop(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::FILES);
        $id = (string) $request->validate(['id' => ['required', 'string', 'max:170']])['id'];
        [$state, $name] = Mods::parts($id);
        $stamp = Keep::stamp();
        $do = [['type' => 'shift', 'in' => self::moves(new Mods($place), $id, fn (string $home, string $name): string => Mods::GONE."/$stamp/$home/$name")]];

        return $state === 'on' ? $this->change($request, $server, 'mods', 'mod_drop', $do, ['name' => $name], self::FILES) : $this->beside($request, $server, 'mods', 'mod_drop', $do, ['name' => $name], self::FILES);
    }

    /** One that was deleted comes back switched off, or goes for good; so does an archive that is not wanted. */
    public function gone(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::FILES);
        $data = $request->validate(['act' => ['required', 'in:back,forget,clear'], 'id' => ['required_unless:act,clear', 'string', 'regex:'.Keep::STAMP], 'name' => ['required', 'string', 'max:220']]);
        [$act, $name] = [$data['act'], $data['name']];
        throw_unless($act === 'clear' ? Mods::archive($name) : Mods::named($name), new Refused('gone', 404));
        if ($act === 'back') {
            throw_unless($this->allowed($server), new Refused('plan', 403));
            $from = Mods::GONE."/{$data['id']}";
            $homes = array_values(array_filter(Mods::HOMES, fn (string $home): bool => $place->files->has("$from/$home/$name")));
            throw_if($homes === [], new Refused('gone', 404));

            return $this->beside($request, $server, 'mods', 'mod_back', [['type' => 'shift', 'in' => array_map(fn (string $home): array => ["$from/$home/$name", Mods::OFF."/$home/$name"], $homes), 'empty' => $from]], ['name' => $name], self::FILES);
        }
        $this->alone($server, function () use ($place, $act, $name, $data): void {
            $some = $act === 'clear' ? [Mods::ARRIVALS."/$name"] : array_map(fn (string $home): string => Mods::GONE."/{$data['id']}/$home/$name", Mods::HOMES);
            $some = array_values(array_filter($some, $place->files->has(...)));
            throw_if($some === [], new Refused('gone', 404));
            $place->files->remove(...$some);
            // An empty folder of a time nobody needs any more.
            $above = $act === 'clear' ? null : Mods::GONE."/{$data['id']}";
            $above !== null && $place->files->tree($above, [], 6) === [] && $place->files->remove($above);
        });
        $this->log($server, $act === 'clear' ? 'upload_dropped' : 'mod_forgot', ['name' => $name]);

        return new JsonResponse(['ok' => true]);
    }

    private static function file(Request $request): string
    {
        $file = $request->validate(['file' => ['required', 'string', 'max:300']])['file'];
        throw_unless(Mods::config($file), new Refused('gone', 404));

        return $file;
    }

    public function config(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::READ);
        $file = self::file($request);
        $cfg = new Cfg($place->files->text(Mods::CONFIG."/$file") ?? throw new Refused('gone', 404));

        return new JsonResponse(['file' => $file, 'mark' => $cfg->mark, 'rows' => $cfg->shown(), 'before' => Keep::all($place->files, Mods::copies($file)), 'state' => (new Console($server))->state()]);
    }

    /** New values, or the whole file as it was before a change. */
    public function write(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::WRITE);
        $file = self::file($request);
        $path = Mods::CONFIG."/$file";
        $back = $request->validate(['back' => ['nullable', 'string', 'regex:'.Keep::STAMP], 'mark' => ['required', 'string', 'max:40']])['back'] ?? null;
        $sent = $request->input('values');
        throw_if($back === null && (! is_array($sent) || $sent === [] || count($sent) > 500), new Refused('value', 422));
        $this->alone($server, function () use ($place, $file, $path, $back, $sent, $request): void {
            Keep::mend($place->files, $path, Mods::copies($file));
            $cfg = new Cfg($place->files->text($path) ?? throw new Refused('gone', 404));
            throw_unless($cfg->mark === $request->input('mark'), new Refused('changed'));
            Keep::put($place->files, $path, $back === null ? $cfg->with($sent) : Keep::text($place->files, Mods::copies($file), $back), Mods::copies($file));
        });
        $this->log($server, $back === null ? 'config' : 'config_back', ['name' => $file]);

        return new JsonResponse(['ok' => true]);
    }
}
