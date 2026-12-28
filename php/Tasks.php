<?php

declare(strict_types=1);

namespace Valheim;

use Closure;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/**
 * What a job does. Each task may be cut off at any place and is called again with what it noted in "s". It gives back the seconds to wait before it is
 * called again, or null when it is finished.
 *
 * Whatever changes places does it in one way, exchange(): first everything is ready beside, then what was there moves aside, then the new moves in.
 * undo() goes the same way back, from wherever it broke off.
 */
final readonly class Tasks
{
    private const int LONGEST = 3600;

    private ServerFiles $files;

    /** @param Closure(array<string, mixed>): mixed $note keeps the state */
    public function __construct(private Place $place, private Job $job, private Closure $note)
    {
        $this->files = $place->files;
    }

    private function worlds(): Worlds
    {
        return new Worlds($this->place, new Sheet($this->place));
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return $this->job->data['s'] ?? [];
    }

    /** Where this job unpacks. */
    private function room(): string
    {
        return Worlds::UNPACKED."/{$this->job->id}-".(int) ($this->job->data['i'] ?? 0);
    }

    /** @param array{sealed: string} $do */
    public function settings(array $do): ?int
    {
        Sheet::now($this->place)->carry($do, $this->job->user());

        return null;
    }

    /** Packs a world into one archive in our folder. @param array{of?: string, why: string} $do */
    public function copy(array $do): ?int
    {
        $s = $this->state();
        $worlds = $this->worlds();
        $of = $s['of'] ?? $do['of'] ?? new Sheet($this->place)->world();
        $names = $s['names'] ?? $worlds->pieces($of);
        if ($names === []) {
            // Before a planned restart there may simply be no world yet.
            throw_if($do['why'] === 'hand', new Refused('gone'));

            return null;
        }
        $made = $this->bundle($this->place->worlds(), $names, ['of' => $of, 'names' => $names] + $s);
        if (is_int($made)) {
            return $made;
        }
        $stamp = Keep::stamp();
        $this->files->folder(Worlds::COPIES."/$stamp");
        $this->files->move([['from' => $made['path'], 'to' => Worlds::COPIES."/$stamp/world.tar.gz"]]);
        $worlds->sign($stamp, $of, $do['why'], $this->job->user()?->username, true, $made['sizes']);
        $do['why'] === 'plan' && $worlds->tidy((int) (new ExtensionSettings('valheim')->get('copies') ?? 10));

        return null;
    }

    /**
     * One archive of some entries of a folder, made in that folder.
     *
     * @param  list<string>  $names
     * @param  array<string, mixed>  $s
     * @return int|array{path: string, sizes: array<string, int>} seconds to wait, or what was made
     */
    private function bundle(string $folder, array $names, array $s): int|array
    {
        $list = fn (): array => array_values(array_filter(array_map(strval(...), array_keys($this->files->in($folder))), fn (string $name): bool => str_ends_with($name, '.tar.gz')));
        if (! isset($s['packing'])) {
            $this->files->fresh();
            $sizes = $this->worlds()->sizes($folder, $names);
            throw_if($sizes === [], new Refused('gone'));
            $s = ['before' => $list(), 'mark' => $this->mark($folder, $names), 'packing' => time()] + $s;
            ($this->note)($s);
            try {
                $this->files->pack($folder, $names);
            } catch (DaemonConnectionException $problem) {
                // Nothing is being packed: asked again, not waited for an hour with the server off.
                ($this->note)(array_diff_key($s, ['packing' => 0]));
                throw $problem;
            }
        }
        $this->files->fresh();
        $made = array_values(array_diff($list(), $s['before']));
        $size = $made === [] ? 0 : (int) $this->files->size("$folder/$made[0]");
        if ($size === 0 || $size !== ($s['seen'] ?? null)) {
            throw_if(time() - $s['packing'] > self::LONGEST, new Refused('copy_failed'));
            ($this->note)(['seen' => $size] + $s);

            return 3;
        }
        if ($s['mark'] !== $this->mark($folder, $names)) {
            // The game saved in between: such a copy may hold two different moments.
            $this->files->remove("$folder/$made[0]");
            throw_if(($s['again'] ?? 0) >= 4, new Refused('restless'));
            ($this->note)(['again' => ($s['again'] ?? 0) + 1] + array_diff_key($s, ['packing' => 0, 'seen' => 0]));

            return 5;
        }

        return ['path' => "$folder/$made[0]", 'sizes' => $this->worlds()->sizes($folder, $names)];
    }

    /** Changes when the game saves. @param list<string> $names */
    private function mark(string $folder, array $names): string
    {
        $this->files->fresh();
        $all = [];
        $walk = function (string $path, array $entry, int $deep) use (&$walk, &$all): void {
            if (! $entry['folder']) {
                $all[] = "$path:{$entry['size']}:{$entry['changed']}";
            } elseif ($deep > 0) {
                foreach ($this->files->in($path) as $name => $one) {
                    $walk("$path/$name", $one, $deep - 1);
                }
            }
        };
        foreach ($names as $name) {
            isset($this->files->in($folder)[$name]) && $walk("$folder/$name", $this->files->in($folder)[$name], 5);
        }
        sort($all);

        return md5(implode("\n", $all));
    }

    /**
     * Unpacks into a folder of our own and looks whether everything arrived.
     *
     * @param  array<string, mixed>  $s  "want": path => size, where it is known
     * @return int|null seconds to wait
     */
    private function unpack(string $archive, string $to, array $s, string $broken): ?int
    {
        if (! isset($s['bringing'])) {
            $this->files->folder($to);
            ($this->note)($s = ['bringing' => time()] + $s);
            try {
                ($this->note)($s = ['told' => $this->files->unpack($archive, $to)] + $s);
            } catch (DaemonConnectionException $problem) {
                throw_if(ServerFiles::refused($problem), new Refused($broken));
                // The node was away or had too much to do: asked again, and the archive is not called broken.
                ($this->note)(array_diff_key($s, ['bringing' => 0]));
                throw $problem;
            }
        }
        $this->files->fresh();
        $there = $this->files->tree($to, [], 8);
        if (isset($s['want'])) {
            if (array_all($s['want'], fn (int $size, string|int $name): bool => ($there[$name] ?? null) === $size)) {
                return null;
            }
            throw_if(($s['told'] ?? false) || time() - $s['bringing'] > self::LONGEST, new Refused($broken));

            return 4;
        }
        $now = md5(json_encode($there) ?: '');
        // Without a word from the node it is finished when nothing grows any more.
        if (! ($s['told'] ?? false) && $now !== ($s['seen'] ?? null)) {
            throw_if(time() - $s['bringing'] > self::LONGEST, new Refused($broken));
            ($this->note)(['seen' => $now] + $s);

            return 8;
        }

        return null;
    }

    /**
     * @param  array{out: list<array{string, string}>, in: list<array{string, string}>}  $swap  each from, to
     */
    private function exchange(array $swap): void
    {
        foreach (['out', 'in'] as $way) {
            $this->files->fresh();
            $moves = [];
            foreach ($swap[$way] as [$from, $to]) {
                if (! $this->files->has($to)) {
                    throw_unless($this->files->has($from), new Refused('gone'));
                    $moves[] = ['from' => $from, 'to' => $to];
                } elseif ($this->files->has($from) && $way === 'in') {
                    // Somebody put something there meanwhile.
                    throw new Refused('there', 409, ['name' => basename($to)]);
                }
            }
            foreach (array_unique(array_map(fn (array $one): string => ServerFiles::above($one['to']), $moves)) as $above) {
                $above === '' || $this->files->folder($above);
            }
            $moves === [] || $this->files->move($moves);
            $this->files->fresh();
            throw_unless(array_all($swap[$way], fn (array $one): bool => $this->files->has($one[1])), new Refused('moved'));
        }
    }

    /** The same way back. Throws when not everything is where it was. @param array<string, mixed> $s */
    public function undo(array $s): void
    {
        $swap = $s['swap'];
        $this->files->fresh();
        $files = $this->files;
        $back = function (array $some) use ($files): void {
            $moves = array_values(array_map(fn (array $one): array => ['from' => $one[1], 'to' => $one[0]], array_filter($some, fn (array $one): bool => $files->has($one[1]) && ! $files->has($one[0]))));
            foreach (array_unique(array_map(fn (array $one): string => ServerFiles::above($one['to']), $moves)) as $above) {
                $above === '' || $files->folder($above);
            }
            $moves === [] || $files->move($moves);
            $files->fresh();
        };
        // The new only came in once everything of before was aside.
        array_all($swap['out'], fn (array $one): bool => $files->has($one[1])) && $back($swap['in']);
        $back($swap['out']);
        throw_unless(array_all($swap['out'], fn (array $one): bool => $files->has($one[0])), new Refused('half'));
        $drop = $swap['drop'] ?? null;
        $drop === null || rescue(fn () => $files->has($drop) && $files->remove($drop), report: false);
    }

    /**
     * Moves only: mods on and off, a mod or a world away and back.
     *
     * @param  array{out?: list<array{string, string}>, in?: list<array{string, string}>, drop?: string, empty?: string}  $do
     */
    public function shift(array $do): ?int
    {
        if (! isset($this->state()['swap'])) {
            foreach ([...($do['out'] ?? []), ...($do['in'] ?? [])] as [$from, $to]) {
                throw_unless($this->files->has($from), new Refused('gone'));
                throw_if($this->files->has($to), new Refused('there', 409, ['name' => basename($to)]));
            }
            ($this->note)(['swap' => ['out' => $do['out'] ?? [], 'in' => $do['in'] ?? [], 'drop' => $do['drop'] ?? null]]);
        }
        $this->exchange($this->state()['swap']);
        // The folder of a time that holds nothing any more.
        isset($do['empty']) && rescue(fn () => $this->files->tree($do['empty'], [], 6) === [] && $this->files->remove($do['empty']), report: false);

        return null;
    }

    /** Deleted with a way back: only put aside. @param array{of: string} $do */
    public function drop(array $do): ?int
    {
        if (! isset($this->state()['swap'])) {
            $worlds = $this->worlds();
            $names = $worlds->pieces($do['of']);
            throw_if($names === [], new Refused('gone'));
            $this->shut($do['of']);
            $this->ready($worlds, $do['of'], $names, 'gone', []);
        }
        $this->exchange($this->state()['swap']);

        return null;
    }

    /** What the game has open is not touched; without an answer it counts as open. */
    private function shut(string $name): void
    {
        $open = $this->worlds()->open(new Console($this->place->server)->now());
        throw_if($open === null || in_array($name, $open, true), new Refused('open'));
    }

    /** Signs what goes aside first, so that also half of it can be found again. @param list<string> $names @param list<array{string, string}> $in */
    private function ready(Worlds $worlds, string $of, array $names, string $why, array $in): void
    {
        $home = $this->place->worlds();
        $stamp = Keep::stamp();
        $names === [] || $worlds->sign($stamp, $of, $why, $this->job->user()?->username, false, $worlds->sizes($home, $names));
        ($this->note)(['swap' => ['out' => array_map(fn (string $name): array => ["$home/$name", Worlds::COPIES."/$stamp/files/$name"], $names), 'in' => $in, 'drop' => $names === [] ? null : Worlds::COPIES."/$stamp"]] + $this->state());
    }

    /** Another name for a world, also in the start command when it is the one of the next start. @param array{of: string, as: string, sealed?: string} $do */
    public function rename(array $do): ?int
    {
        if (! isset($this->state()['swap'])) {
            $worlds = $this->worlds();
            $names = $worlds->pieces($do['of']);
            throw_if($names === [], new Refused('gone'));
            throw_if($worlds->pieces($do['as']) !== [], new Refused('there', 409, ['name' => $do['as']]));
            $this->shut($do['of']);
            $home = $this->place->worlds();
            $this->ready($worlds, $do['of'], [], 'back', array_map(fn (string $name): array => ["$home/$name", "$home/{$do['as']}".substr($name, strlen($do['of']))], $names));
        }
        $this->exchange($this->state()['swap']);
        isset($do['sealed']) && $this->settings($do);

        return null;
    }

    /** A new world: with a seed it begins with its small file, else the game makes everything. @param array{name: string, seed: ?string, sealed: string} $do */
    public function fresh(array $do): ?int
    {
        if ($do['seed'] !== null) {
            if (! isset($this->state()['swap'])) {
                throw_if($this->worlds()->pieces($do['name']) !== [], new Refused('there', 409, ['name' => $do['name']]));
                $file = $this->room().'/new.fwl';
                Keep::put($this->files, $file, Seed::file($do['name'], $do['seed']));
                ($this->note)(['swap' => ['out' => [], 'in' => [[$file, $this->place->worlds()."/{$do['name']}.fwl"]]]]);
            }
            $this->exchange($this->state()['swap']);
        }
        $this->settings($do);

        return null;
    }

    /**
     * Brings a world into place: a copy of ours, a backup of the game, an upload, or another world once more under a new name. Where it comes from
     * stays as it is until everything is in place.
     *
     * @param  array{from: string, id: string, as: string, replace: bool}  $do
     */
    public function bring(array $do): ?int
    {
        $s = $this->state();
        $worlds = $this->worlds();
        $home = $this->room();
        $in = "$home/in";
        if (! isset($s['swap'])) {
            if (! isset($s['archive'])) {
                $s = $this->source($do, $worlds, $s, $home);
                if (is_int($s)) {
                    return $s;
                }
                ($this->note)($s);
            }
            if (($wait = $this->unpack($s['archive'], $in, $s, $do['from'] === 'file' ? 'archive' : 'copy_broken')) !== null) {
                return $wait;
            }
            $s = $this->state();
            $found = $worlds->find($in, $s['base'] ?? '');
            if (count($found) > 1) {
                // Old worlds are often packed together with the backups of the game.
                $found = array_values(array_filter($found, fn (array $one): bool => ! Worlds::backup($one['name']))) ?: $found;
            }
            if (count(array_unique(array_column($found, 'name'))) === 1 && ($folders = array_filter($found, fn (array $one): bool => $one['folder'])) !== []) {
                // The files of before 1.0 may still lie beside the folder the game made of them.
                $found = array_values($folders);
            }
            throw_if($found === [], new Refused('no_world_in'));
            throw_if(count($found) > 1, new Refused('many_worlds'));
            $one = $found[0];
            throw_if($do['from'] === 'file' && ! $one['folder'] && ! in_array("{$one['name']}.db", $one['files'], true), new Refused('half_pair'));
            $to = $this->place->worlds()."/{$do['as']}";
            $new = $one['folder'] ? [[$one['in'], $to]] : array_map(fn (string $file): array => ["{$one['in']}/$file", $to.substr($file, strlen($one['name']))], $one['files']);
            $old = $worlds->pieces($do['as']);
            throw_if($old !== [] && ! $do['replace'], new Refused('there', 409, ['name' => $do['as']]));
            $this->shut($do['as']);
            $this->ready($worlds, $do['as'], $old, 'back', $new);
        }
        $this->exchange($this->state()['swap']);
        // It is in place: that the tidying did not work changes nothing about it.
        rescue(function () use ($do): void {
            $this->clear();
            $arrived = Worlds::ARRIVALS.'/';
            $left = $do['from'] === 'file' ? array_values(array_filter(str_ends_with(strtolower($do['id']), '.zip') ? [$arrived.$do['id']] : ["$arrived{$do['id']}.db", "$arrived{$do['id']}.fwl"], $this->files->has(...))) : [];
            $left === [] || $this->files->remove(...$left);
        }, report: false);

        return null;
    }

    /** @param array<string, mixed> $do @param array<string, mixed> $s @return int|array<string, mixed> */
    private function source(array $do, Worlds $worlds, array $s, string $home): int|array
    {
        $names = null;
        $folder = $this->place->worlds();
        if ($do['from'] === 'copy') {
            $note = $worlds->note($do['id']) ?? throw new Refused('gone');
            $folder = Worlds::COPIES."/{$do['id']}/files";
            if ($note['packed']) {
                throw_unless($this->files->has(Worlds::COPIES."/{$do['id']}/world.tar.gz"), new Refused('gone'));

                return ['archive' => Worlds::COPIES."/{$do['id']}/world.tar.gz", 'want' => $note['files'], 'base' => $note['of']] + $s;
            }
            $names = array_map(strval(...), array_keys(array_filter($this->files->in($folder), fn (array $entry): bool => ! str_ends_with($entry['name'], '.tar.gz'))));
        } elseif ($do['from'] === 'file' && Mods::archive($do['id'])) {
            $path = Worlds::ARRIVALS."/{$do['id']}";
            throw_unless($this->files->has($path), new Refused('gone'));
            Entries::check($this->files, $path, Worlds::room($this->place->server));

            return ['archive' => $path, 'base' => substr($do['id'], 0, -4)] + $s;
        } elseif ($do['from'] === 'file') {
            $folder = Worlds::ARRIVALS;
            $names = array_values(array_filter(["{$do['id']}.db", "{$do['id']}.fwl"], fn (string $file): bool => $this->files->has("$folder/$file")));
        } else {
            $names = $worlds->pieces($do['id']);
        }
        throw_if($names === [], new Refused('gone'));
        // Packed and unpacked again: the way the node makes a second one of a whole folder.
        $made = $this->bundle($folder, $names, $s);
        if (is_int($made)) {
            return $made;
        }
        $this->files->folder($home);
        $this->files->move([['from' => $made['path'], 'to' => "$home/pack.tar.gz"]]);

        return ['archive' => "$home/pack.tar.gz", 'want' => $made['sizes'], 'base' => $do['id']];
    }

    /** The node fetches a mod from Thunderstore. @param array{owner: string, name: string, version: string, file: string} $do */
    public function fetch(array $do): ?int
    {
        $s = $this->state();
        $path = Mods::ARRIVALS."/{$do['file']}";
        if (! isset($s['pull'])) {
            $this->files->folder(Mods::ARRIVALS);
            $this->files->has($path) && $this->files->remove($path);
            $file = Store::file($do['owner'], $do['name'], $do['version'], Worlds::room($this->place->server));
            try {
                $id = (string) Daemon::server($this->place->server)->files()->pull($file['url'], '/'.Mods::ARRIVALS, ['filename' => $do['file']])->json('identifier');
            } catch (DaemonConnectionException $problem) {
                throw ServerFiles::refused($problem) ? new Refused('fetch_failed') : $problem;
            }
            ($this->note)(['pull' => $id, 'size' => $file['size'], 'from' => time()]);

            return 2;
        }
        $running = DaemonConnection::forNode($this->place->server->node)->request('GET', "/api/servers/{$this->place->server->uuid}/files/pull")->json('downloads');
        if (array_any(is_array($running) ? $running : [], fn (mixed $one): bool => is_array($one) && ($one['Identifier'] ?? '') === $s['pull']) && time() - $s['from'] < 1200) {
            return 2;
        }
        $this->files->fresh();
        // A whole file has the size its host named.
        if ($this->files->size($path) !== $s['size']) {
            $this->files->has($path) && $this->files->remove($path);
            throw new Refused('fetch_failed');
        }

        return null;
    }

    /**
     * Unpacks a mod and puts its parts where the loader looks for them.
     *
     * @param  array{file: string, folder: ?string, about: array<string, mixed>|null, loader: bool, replace: bool}  $do
     */
    public function place(array $do): ?int
    {
        throw_unless(Mods::archive($do['file']), new Refused('gone'));
        $archive = Mods::ARRIVALS."/{$do['file']}";
        $home = $this->room();
        $s = $this->state();
        if (! isset($s['swap'])) {
            if (! isset($s['checked'])) {
                throw_unless($this->files->has($archive), new Refused('gone'));
                Entries::check($this->files, $archive, Worlds::room($this->place->server));
                ($this->note)($s = ['checked' => true]);
            }
            if (($wait = $this->unpack($archive, "$home/in", $s, 'archive')) !== null) {
                return $wait;
            }
            $s = $this->state();
            $root = $this->root("$home/in", $do['loader'] ? 'BepInExPack_Valheim' : null);
            ($this->note)(['swap' => $do['loader'] ? $this->loader($root) : $this->mod($root, $home, $do)] + $s);
        }
        $this->exchange($this->state()['swap']);
        rescue(function () use ($do, $archive): void {
            if ($do['about'] !== null) {
                $do['loader'] || $this->files->folder(Mods::NOTES);
                Keep::put($this->files, $do['loader'] ? Mods::LOADER : Mods::NOTES."/{$do['folder']}.json", json_encode($do['about'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            }
            $this->files->has($archive) && $this->files->remove($archive);
            $old = $do['loader'] ? $this->state()['swap']['drop'] : null;
            $old !== null && $this->files->has($old) && $this->files->remove($old);
            $this->clear();
        }, report: false);

        return null;
    }

    /** Some pack everything into one more folder. */
    private function root(string $folder, ?string $called): string
    {
        for ($deep = 0; $deep < 3; $deep++) {
            $in = array_diff_key($this->files->in($folder), ['__MACOSX' => 0]);
            if ($called !== null && ($in[$called]['folder'] ?? false)) {
                return "$folder/$called";
            }
            $folders = array_filter($in, fn (array $entry): bool => $entry['folder']);
            if (isset($in['manifest.json']) || count($folders) !== 1 || count($in) !== 1 || in_array(strtolower((string) array_key_first($folders)), ['bepinex', 'plugins', 'patchers', 'config'], true)) {
                return $folder;
            }
            $folder .= '/'.array_key_first($folders);
        }

        return $folder;
    }

    /** @param array<string, mixed> $do @return array<string, mixed> */
    private function mod(string $root, string $home, array $do): array
    {
        $tree = array_map(strval(...), array_keys($this->files->tree($root, [], 8)));
        throw_unless(in_array('manifest.json', $tree, true) || array_any($tree, fn (string $file): bool => preg_match('/\.dll$/i', $file) === 1), new Refused('no_mod'));
        $mods = new Mods($this->place);
        $name = $do['folder'];
        $state = $mods->homes('off', $name) !== [] && $mods->homes('on', $name) === [] ? 'off' : 'on';
        // Sorted into our own folder first, so that the change itself is only a few moves.
        $out = "$home/out";
        $this->files->folder("$out/plugins/$name");
        $config = [];
        foreach ([$root, "$root/BepInEx"] as $layer) {
            foreach ($this->files->in($layer) as $entry => $one) {
                $entry = (string) $entry;
                $part = $one['folder'] ? strtolower($entry) : '';
                if (in_array($part, ['bepinex', 'core', '__macosx'], true)) {
                    // The loader is never changed by a mod.
                    continue;
                }
                if ($part === 'config') {
                    foreach (array_keys($this->files->in("$layer/$entry")) as $file) {
                        // What somebody set already stays.
                        $this->files->has(Mods::CONFIG."/$file") || $config[] = ["$layer/$entry/$file", Mods::CONFIG."/$file"];
                    }
                } elseif ($part === 'plugins' || $part === 'patchers') {
                    $this->sort("$layer/$entry", array_keys($this->files->in("$layer/$entry")), "$out/$part/$name");
                } else {
                    $this->sort($layer, [$entry], "$out/plugins/$name");
                }
            }
        }
        $stamp = Keep::stamp();
        $swap = ['out' => [], 'in' => [], 'drop' => Mods::GONE."/$stamp"];
        foreach (['on', 'off'] as $there) {
            foreach ($mods->homes($there, $name) as $part) {
                throw_unless($do['replace'], new Refused('there', 409, ['name' => $name]));
                $swap['out'][] = [Mods::base($there)."/$part/$name", Mods::GONE."/$stamp/$part/$name"];
            }
        }
        foreach (Mods::HOMES as $part) {
            $this->files->has("$out/$part/$name") && $swap['in'][] = ["$out/$part/$name", Mods::base($state)."/$part/$name"];
        }
        $swap['in'] = [...$swap['in'], ...$config];

        return $swap;
    }

    /** @param list<string|int> $names */
    private function sort(string $from, array $names, string $to): void
    {
        $this->files->folder($to);
        $moves = array_values(array_map(fn (string|int $name): array => ['from' => "$from/$name", 'to' => "$to/$name"], array_filter($names, fn (string|int $name): bool => ! $this->files->has("$to/$name"))));
        $moves === [] || $this->files->move($moves);
    }

    /** The loader goes into the root of the server, beside the game. Its settings stay as they are. @return array<string, mixed> */
    private function loader(string $root): array
    {
        throw_unless($this->files->has("$root/BepInEx/core"), new Refused('no_mod'));
        $old = ServerFiles::OURS.'/loader-old/'.Keep::stamp();
        $swap = ['out' => [], 'in' => [], 'drop' => $old];
        foreach (['.doorstop_version', 'doorstop_config.ini', 'doorstop_libs', 'winhttp.dll', 'start_server_bepinex.sh', 'start_game_bepinex.sh', 'changelog.txt', 'BepInEx/core'] as $part) {
            if ($this->files->has("$root/$part")) {
                $this->files->has($part) && $swap['out'][] = [$part, "$old/$part"];
                $swap['in'][] = ["$root/$part", $part];
            }
        }
        foreach (['config/BepInEx.cfg', 'plugins', 'patchers'] as $part) {
            $this->files->has("$root/BepInEx/$part") && ! $this->files->has("BepInEx/$part") && $swap['in'][] = ["$root/BepInEx/$part", "BepInEx/$part"];
        }

        return $swap;
    }

    /** What was unpacked and is needed no more. */
    public function clear(): void
    {
        $this->files->fresh();
        $all = array_filter(array_map(strval(...), array_keys($this->files->in(Worlds::UNPACKED))), fn (string $name): bool => str_starts_with($name, "{$this->job->id}-"));
        $all === [] || $this->files->remove(...array_map(fn (string $name): string => Worlds::UNPACKED."/$name", array_values($all)));
    }
}
