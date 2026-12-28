<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Support\Facades\Cache;

/**
 * Mods are folders in BepInEx/plugins, some with a second part in BepInEx/patchers. One that is switched off lies in our own folder, and one that was
 * deleted or replaced lies there too, until somebody deletes it for good. "on/Owner-Name" names one here.
 */
final readonly class Mods
{
    public const string OFF = ServerFiles::OURS.'/mods-off';

    public const string GONE = ServerFiles::OURS.'/mods-gone';

    public const string NOTES = ServerFiles::OURS.'/mods';

    public const string ARRIVALS = ServerFiles::OURS.'/arrivals/mods';

    public const string LOADER = ServerFiles::OURS.'/loader.json';

    public const string CONFIG = 'BepInEx/config';

    public const array HOMES = ['plugins', 'patchers'];

    public function __construct(private Place $place) {}

    /** @return array{string, string} on or off, its name */
    public static function parts(string $id): array
    {
        throw_unless(preg_match('~^(on|off)/([^/]{1,150})$~Du', $id, $part) === 1 && self::named($part[2]), new Refused('gone', 404));

        return [$part[1], $part[2]];
    }

    public static function named(string $name): bool
    {
        return preg_match('~^[^/\\\\\x00-\x1f\x7f.][^/\\\\\x00-\x1f\x7f]{0,149}$~Du', $name) === 1;
    }

    public static function base(string $state): string
    {
        return $state === 'on' ? 'BepInEx' : self::OFF;
    }

    /** Where the parts of one lie now: plugins, patchers or both. @return list<string> */
    public function homes(string $state, string $name): array
    {
        return array_values(array_filter(self::HOMES, fn (string $home): bool => isset($this->place->files->in(self::base($state)."/$home")[$name])));
    }

    /** @return list<string> */
    public function names(string $state): array
    {
        $all = [];
        foreach (self::HOMES as $home) {
            foreach ($this->place->files->in(self::base($state)."/$home") as $name => $entry) {
                if (self::named((string) $name) && ($entry['folder'] || preg_match('/\.dll$/i', (string) $name) === 1)) {
                    $all[(string) $name] = true;
                }
            }
        }
        throw_if(count($all) > 500, new Refused('too_many'));

        return array_map(strval(...), array_keys($all));
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $all = [];
        foreach (['on', 'off'] as $state) {
            foreach ($this->names($state) as $name) {
                $all[] = ['id' => "$state/$name", 'folder' => $name, 'on' => $state === 'on'] + $this->about($state, $name);
            }
        }
        usort($all, fn (array $one, array $other): int => strcasecmp((string) $one['name'], (string) $other['name']));

        return $all;
    }

    /** @return array<string, mixed> */
    private function about(string $state, string $name): array
    {
        $folder = self::base($state).'/plugins';
        $entry = $this->place->files->in($folder)[$name] ?? null;
        $none = ['name' => $name, 'owner' => null, 'version' => null, 'about' => null, 'needs' => [], 'sides' => null];
        if (! ($entry['folder'] ?? false)) {
            return $none;
        }

        // The same folder at the same time holds the same words: not asked of the node at every look.
        return Cache::remember('valheim:mod:'.md5("{$this->place->server->uuid}/$folder/$name/{$entry['changed']}"), 86_400, function () use ($folder, $name, $none): array {
            $manifest = json_decode((string) preg_replace('/^\x{feff}/u', '', $this->place->files->text("$folder/$name/manifest.json", 200_000) ?? ''), true, 8);
            $note = json_decode($this->place->files->text(self::NOTES."/$name.json", 20_000) ?? '', true, 8);
            $word = fn (mixed $from, string $key, int $most): ?string => is_string($from[$key] ?? null) && $from[$key] !== '' ? mb_substr(mb_scrub($from[$key]), 0, $most) : null;
            $owner = $word($note, 'owner', 80) ?? (preg_match('/^([A-Za-z0-9_]+)-[A-Za-z0-9_]+$/D', $name, $part) === 1 ? $part[1] : null);

            return ['name' => $word($manifest, 'name', 100) ?? $name, 'owner' => $owner, 'version' => $word($manifest, 'version_number', 30), 'about' => $word($manifest, 'description', 300),
                'needs' => array_values(array_filter(is_array($manifest['dependencies'] ?? null) ? $manifest['dependencies'] : [], fn (mixed $one): bool => is_string($one) && Store::named($one) !== null)),
                'sides' => in_array($note['sides'] ?? null, ['both', 'server', 'client'], true) ? $note['sides'] : null] + $none;
        });
    }

    /** @return array{there: bool, version: ?string} */
    public function loader(): array
    {
        $core = $this->place->files->in('BepInEx/core');
        $there = isset($core['BepInEx.dll']) || isset($core['BepInEx.Preloader.dll']) || isset($core['BepInEx.Core.dll']);
        $version = $there ? json_decode($this->place->files->text(self::LOADER, 10_000) ?? '', true, 4)['version'] ?? null : null;

        return ['there' => $there, 'version' => is_string($version) && preg_match(Store::VERSION, $version) === 1 ? $version : null];
    }

    /** @return list<array{id: string, name: string, at: string}> */
    public function gone(): array
    {
        $all = [];
        foreach ($this->place->files->in(self::GONE) as $stamp => $entry) {
            if ($entry['folder'] && preg_match(Keep::STAMP, (string) $stamp) === 1) {
                foreach (self::HOMES as $home) {
                    foreach (array_keys($this->place->files->in(self::GONE."/$stamp/$home")) as $name) {
                        self::named((string) $name) && $all["$stamp/$name"] = ['id' => (string) $stamp, 'name' => (string) $name, 'at' => Keep::when((string) $stamp)];
                    }
                }
            }
        }
        krsort($all);

        return array_values($all);
    }

    /** @return list<array{name: string, size: int, changed: string}> */
    public function arrivals(): array
    {
        $all = array_filter($this->place->files->in(self::ARRIVALS), fn (array $entry): bool => ! $entry['folder'] && self::archive($entry['name']));

        return array_values(array_map(fn (array $entry): array => ['name' => $entry['name'], 'kind' => 'zip', 'size' => $entry['size'], 'changed' => $entry['changed']], $all));
    }

    public static function archive(string $name): bool
    {
        return preg_match('/^[^\/\\\\\x00-\x1f]{1,200}\.zip$/Diu', $name) === 1 && ! str_contains($name, '..') && $name[0] !== '.';
    }

    /** The files with settings of mods. @return list<array{file: string, size: int, changed: string}> */
    public function configs(): array
    {
        $all = [];
        foreach ($this->place->files->in(self::CONFIG) as $name => $entry) {
            foreach ($entry['folder'] && self::named((string) $name) ? $this->place->files->in(self::CONFIG."/$name") : [$name => $entry] as $below => $one) {
                $file = $entry['folder'] ? "$name/$below" : (string) $name;
                $one['folder'] || ! self::config($file) || $all[] = ['file' => $file, 'size' => $one['size'], 'changed' => $one['changed']];
            }
        }
        usort($all, fn (array $one, array $other): int => strcasecmp($one['file'], $other['file']));

        return $all;
    }

    public static function config(string $file): bool
    {
        $parts = explode('/', $file);

        return count($parts) <= 2 && array_all($parts, self::named(...)) && preg_match('/\.cfg$/iD', $file) === 1 && strlen($file) <= 300;
    }

    public static function copies(string $file): string
    {
        return ServerFiles::OURS.'/config/'.md5($file);
    }
}
