<?php

declare(strict_types=1);

namespace Valheim;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;

/**
 * Worlds in the folder worlds_local. Since version 1.0 a world is a folder with its name; before it was a pair of files, .db and .fwl. Both are handled,
 * and the backups the game makes itself lie beside them. Nothing is written over or deleted at once: what goes away becomes a copy.
 */
final class Worlds
{
    public const string COPIES = ServerFiles::OURS.'/worlds';

    public const string ARRIVALS = ServerFiles::OURS.'/arrivals/worlds';

    public const string UNPACKED = ServerFiles::OURS.'/unpacked';

    /** A name somebody gives here. */
    public const string NEW = '/^[\p{L}\p{N}](?:[\p{L}\p{N} _-]{0,38}[\p{L}\p{N}])?$/Du';

    /** The game writes 20260128-101500 since 1.0 and 20260128101500 before. */
    private const string BACKUP = '/^(.+)_backup_(?:[a-z]+-)?(20\d\d)(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])-?([01]\d|2[0-3])([0-5]\d)([0-5]\d)$/Du';

    private const string FILE = '/^(.+)\.(?:db|fwl)$/Du';

    /** How many are measured in one look. */
    private const int MEASURED = 12;

    public function __construct(private readonly Place $place, private readonly Sheet $sheet) {}

    public static function named(string $name): bool
    {
        return preg_match('~^[^/\\\\\x00-\x1f\x7f.:*?"<>|\s-][^/\\\\\x00-\x1f\x7f:*?"<>|]{0,99}$~Du', $name) === 1 && ! str_ends_with($name, ' ');
    }

    /** The most an archive may unpack to: no more than the disk of the server takes. */
    public static function room(Server $server): int
    {
        return min(20_000_000_000, $server->disk > 0 ? $server->disk * 1_048_576 : 20_000_000_000);
    }

    /** @return array<string, array{name: string, size: int, changed: string, folder: bool}> */
    private function entries(): array
    {
        return $this->place->files->in($this->place->worlds());
    }

    /** What belongs to a world, or to a backup of the game, by its name. @return list<string> empty: there is none */
    public function pieces(string $name): array
    {
        $in = $this->entries();
        $all = array_values(array_filter(["$name.db", "$name.fwl", "$name.db.old", "$name.fwl.old"], fn (string $file): bool => isset($in[$file]) && ! $in[$file]['folder']));
        if ($in[$name]['folder'] ?? false) {
            return [$name, ...$all];
        }

        return array_intersect($all, ["$name.db", "$name.fwl"]) === [] ? [] : $all;
    }

    /** @return list<string> every world, without the backups of the game */
    public function names(): array
    {
        return array_values(array_filter(array_keys($this->groups()), fn (string|int $name): bool => preg_match(self::BACKUP, (string) $name) !== 1));
    }

    /** @return array<string, true> */
    private function groups(): array
    {
        $all = [];
        foreach ($this->entries() as $name => $entry) {
            $name = (string) $name;
            $base = $entry['folder'] ? $name : (preg_match(self::FILE, $name, $part) === 1 ? $part[1] : null);
            $base !== null && self::named($base) && $all[$base] = true;
        }

        return $all;
    }

    public static function backup(string $name): bool
    {
        return preg_match(self::BACKUP, $name) === 1;
    }

    /** @return list<array<string, mixed>> */
    public function all(?array $open): array
    {
        $worlds = $backups = [];
        foreach (array_keys($this->groups()) as $name) {
            $name = (string) $name;
            if (preg_match(self::BACKUP, $name, $part) === 1) {
                $backups[$part[1]][] = ['id' => $name, 'at' => "$part[2]-$part[3]-$part[4]T$part[5]:$part[6]:$part[7]", 'size' => null];
            } else {
                $worlds[$name] = true;
            }
        }
        $all = [];
        foreach (array_keys($worlds + $backups) as $name) {
            $name = (string) $name;
            $mine = $backups[$name] ?? [];
            usort($mine, fn (array $one, array $other): int => strcmp($other['at'], $one['at']));
            $in = $this->entries();
            $folder = $in[$name]['folder'] ?? false;
            $changed = $folder ? $in[$name]['changed'] : max($in["$name.db"]['changed'] ?? '', $in["$name.fwl"]['changed'] ?? '');
            $all[] = ['name' => $name, 'there' => isset($worlds[$name]), 'kind' => $folder ? 'folder' : 'pair', 'used' => $name === $this->sheet->world(), 'open' => $open === null || in_array($name, $open, true),
                'size' => null, 'changed' => $changed, 'seed' => null, 'whole' => true, 'backups' => $mine];
        }
        usort($all, fn (array $one, array $other): int => [$other['used'], $other['there'], $other['changed']] <=> [$one['used'], $one['there'], $one['changed']]);
        foreach (array_slice(array_keys($all), 0, self::MEASURED) as $n) {
            $name = $all[$n]['name'];
            $files = $all[$n]['kind'] === 'folder' && $all[$n]['there'] ? $this->place->files->in($this->place->worlds()."/$name") : [];
            // Moved away by a job since the first look.
            $all[$n]['there'] = $all[$n]['there'] && $this->pieces($name) !== [];
            foreach ($files as $file => $entry) {
                $entry['folder'] || $all[$n]['changed'] = max($all[$n]['changed'], $entry['changed']);
            }
            $all[$n]['size'] = array_sum($this->sizes($this->place->worlds(), $this->pieces($name)));
            // A folder without the main file of a world is something else, or half of one.
            $all[$n]['whole'] = ! $all[$n]['there'] || ($all[$n]['kind'] === 'pair' ? isset($this->entries()["$name.fwl"]) : self::main($files));
            if ($all[$n]['kind'] === 'pair' && ($this->entries()["$name.fwl"]['size'] ?? 100_000) < 65_536) {
                $all[$n]['seed'] = Seed::read($this->place->files->text($this->place->worlds()."/$name.fwl") ?? '')['seed'] ?? null;
            }
            foreach (array_slice(array_keys($all[$n]['backups']), 0, 8) as $k) {
                $all[$n]['backups'][$k]['size'] = array_sum($this->sizes($this->place->worlds(), $this->pieces($all[$n]['backups'][$k]['id'])));
            }
        }

        return array_values(array_filter($all, fn (array $one): bool => $one['there'] || $one['backups'] !== []));
    }

    /** @param array<string, mixed> $files */
    private static function main(array $files): bool
    {
        return array_any(array_keys($files), fn (string|int $file): bool => preg_match('/^_main\.\d+\.(?:fwl2|db2|ok|chunks)$/D', (string) $file) === 1);
    }

    /** @param list<string> $names @return array<string, int> path below the folder => size */
    public function sizes(string $folder, array $names): array
    {
        $in = $this->place->files->in($folder);
        $all = [];
        foreach ($names as $name) {
            if ($in[$name]['folder'] ?? false) {
                foreach ($this->place->files->tree("$folder/$name", [], 5) as $below => $size) {
                    $all["$name/$below"] = $size;
                }
            } elseif (isset($in[$name])) {
                $all[$name] = $in[$name]['size'];
            }
        }

        return $all;
    }

    /**
     * The worlds the game has open right now. Null: that cannot be said, so it may be any of them.
     *
     * @param  array{state: string, up: int, memory: int}  $now
     * @return list<string>|null
     */
    public function open(array $now): ?array
    {
        if ($now['state'] === 'offline') {
            return [];
        }
        $said = rescue(fn (): ?string => Story::look($this->place->server, $now)['world'], null, false);
        if ($said !== null) {
            return [$said];
        }
        // The start command may have changed since the start.
        $start = CarbonImmutable::createFromTimestamp(time() - $now['up'] + 5);
        if ($now['up'] <= 0 || $this->place->server->updated_at > $start || ServerVariable::query()->where('server_id', $this->place->server->id)->where('updated_at', '>', $start)->exists()) {
            return null;
        }

        return [$this->sheet->world()];
    }

    /**
     * Worlds in an unpacked folder.
     *
     * @return list<array{name: string, in: string, folder: bool, files: list<string>}> folder: "in" itself is the world; else its files lie in there
     */
    public function find(string $folder, string $called, int $deep = 4): array
    {
        $in = $this->place->files->in($folder);
        if (self::main($in)) {
            return [['name' => $called, 'in' => $folder, 'folder' => true, 'files' => []]];
        }
        $all = [];
        foreach ($in as $name => $entry) {
            $name = (string) $name;
            if ($entry['folder']) {
                $deep > 0 && $name !== '__MACOSX' && $all = [...$all, ...$this->find("$folder/$name", $name, $deep - 1)];
            } elseif (preg_match('/^(.+)\.fwl$/Du', $name, $part) === 1 && ! str_starts_with($name, '.')) {
                $all[] = ['name' => $part[1], 'in' => $folder, 'folder' => false, 'files' => array_values(array_filter(["$part[1].fwl", "$part[1].db", "$part[1].fwl.old", "$part[1].db.old"], fn (string $file): bool => isset($in[$file])))];
            }
            throw_if(count($all) > 500, new Refused('too_many'));
        }

        return $all;
    }

    /** What was uploaded or put there by SFTP. @return list<array{name: string, kind: string, size: int, changed: string}> kind: zip, pair, half */
    public function arrivals(): array
    {
        $in = array_filter($this->place->files->in(self::ARRIVALS), fn (array $entry): bool => ! $entry['folder']);
        $all = [];
        foreach ($in as $name => $entry) {
            $name = (string) $name;
            if (Mods::archive($name)) {
                $all[] = ['name' => $name, 'kind' => 'zip', 'size' => $entry['size'], 'changed' => $entry['changed']];
            } elseif (preg_match(self::FILE, $name, $part) === 1 && self::named($part[1])) {
                $both = isset($in["$part[1].db"], $in["$part[1].fwl"]);
                if (! $both || str_ends_with($name, '.fwl')) {
                    $all[] = ['name' => $both ? $part[1] : $name, 'kind' => $both ? 'pair' : 'half', 'size' => $entry['size'] + ($both ? $in["$part[1].db"]['size'] : 0), 'changed' => $entry['changed']];
                }
            }
        }

        return $all;
    }

    /** @return list<array<string, mixed>> */
    public function copies(): array
    {
        $all = [];
        foreach ($this->place->files->in(self::COPIES) as $stamp => $entry) {
            $note = $entry['folder'] && preg_match(Keep::STAMP, (string) $stamp) === 1 ? $this->note((string) $stamp) : null;
            if ($note !== null) {
                $all[] = ['id' => (string) $stamp, 'at' => $note['at'], 'of' => $note['of'], 'why' => $note['why'], 'by' => $note['by'], 'packed' => $note['packed'],
                    'size' => $this->place->files->size(self::COPIES."/$stamp/world.tar.gz") ?? array_sum($note['files'])];
            }
        }
        usort($all, fn (array $one, array $other): int => strcmp($other['id'], $one['id']));

        return $all;
    }

    /** @return array{of: string, why: string, by: ?string, at: string, packed: bool, files: array<string, int>}|null null: no copy, or one that is not finished */
    public function note(string $stamp): ?array
    {
        throw_unless(preg_match(Keep::STAMP, $stamp) === 1, new Refused('gone', 404));
        $note = json_decode($this->place->files->text(self::COPIES."/$stamp/note.json", 10_000_000) ?? '', true, 8);
        // The file lies where people can write: it is not believed.
        if (! is_array($note) || ! is_string($note['of'] ?? null) || ! is_array($note['files'] ?? null) || ! self::named($note['of'])) {
            return null;
        }
        $files = array_filter($note['files'], fn (mixed $size, int|string $path): bool => is_int($size) && ! str_contains((string) $path, '..'), ARRAY_FILTER_USE_BOTH);

        return ['of' => $note['of'], 'why' => in_array($note['why'] ?? null, ['hand', 'plan', 'back', 'gone'], true) ? $note['why'] : 'hand', 'by' => is_string($note['by'] ?? null) ? mb_substr($note['by'], 0, 100) : null,
            'at' => Keep::when($stamp), 'packed' => ($note['packed'] ?? true) === true, 'files' => $files];
    }

    /** @param array<string, int> $files */
    public function sign(string $stamp, string $of, string $why, ?string $by, bool $packed, array $files): void
    {
        Keep::put($this->place->files, self::COPIES."/$stamp/note.json", json_encode(['of' => $of, 'why' => $why, 'by' => $by, 'packed' => $packed, 'files' => (object) $files], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
    }

    /** Copies planned restarts made, over the number the owner of the panel chose. Those made by hand and what was replaced or deleted stay. */
    public function tidy(int $most): void
    {
        $old = array_slice(array_values(array_filter($this->copies(), fn (array $copy): bool => $copy['why'] === 'plan')), max(1, $most));
        $old === [] || $this->place->files->remove(...array_map(fn (array $copy): string => self::COPIES."/{$copy['id']}", $old));
    }
}
