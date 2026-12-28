<?php

declare(strict_types=1);

namespace Valheim;

use Throwable;

/** Writes a file so that it is never half, and keeps what was there before. */
final class Keep
{
    private const int MOST = 30;

    public const string STAMP = '/^\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d-[0-9a-f]{4}$/D';

    public static function stamp(): string
    {
        // The end is the part of the second: what came first in the same second stands first in the list too.
        $now = microtime(true);

        return gmdate('Y-m-d_H-i-s', (int) $now).sprintf('-%04x', (int) (fmod($now, 1) * 0x10000));
    }

    /**
     * The new text goes beside the file and is read back, and only a whole one takes its place. A disk that is full or a node that goes away
     * in between leaves the old file as it was.
     *
     * @param  string|null  $folder  where the state before is kept
     */
    public static function put(ServerFiles $files, string $path, string $text, ?string $folder = null): void
    {
        $new = "$path.new";
        ServerFiles::above($path) === '' || $files->folder(ServerFiles::above($path));
        // A link is not read, so what it leads to would be written over without a copy.
        throw_if($files->linked($path), new Refused('link'));
        try {
            $files->has($new) && $files->remove($new);
            $files->write($new, $text);
            throw_unless($files->text($new, 10_000_000) === $text, new Refused('not_whole'));
        } catch (Throwable $problem) {
            rescue(fn () => $files->remove($new), report: false);
            throw ServerFiles::full($problem) ? new Refused('full') : $problem;
        }
        $there = $files->size($path) !== null;
        $copy = $folder !== null ? "$folder/".self::stamp().'.old' : "$path.old";
        if ($there) {
            ServerFiles::above($copy) === '' || $files->folder(ServerFiles::above($copy));
            $folder !== null || ! $files->has($copy) || $files->remove($copy);
            $files->move([['from' => $path, 'to' => $copy]]);
        }
        try {
            $files->move([['from' => $new, 'to' => $path]]);
            throw_if($files->size($path) === null, new Refused('not_whole'));
        } catch (Throwable $problem) {
            // The node may be away for a moment only.
            $there && rescue(fn () => retry(3, function () use ($files, $path, $copy): void {
                $files->fresh();
                $files->has($path) || $files->move([['from' => $copy, 'to' => $path]]);
            }, 400), report: false);
            throw $problem;
        }
        if ($there) {
            // It is written: that the tidying did not work changes nothing about it.
            rescue(fn () => $folder !== null ? self::tidy($files, $folder) : $files->remove($copy), report: false);
        }
    }

    /**
     * A file that lies aside because a change broke off between two moves comes back before anybody writes a new one over nothing.
     */
    public static function mend(ServerFiles $files, string $path, string $folder): void
    {
        if ($files->has("$path.new") && ! $files->has($path) && ($last = self::all($files, $folder)[0]['id'] ?? null) !== null) {
            $files->move([['from' => "$folder/$last.old", 'to' => $path]]);
            $files->remove("$path.new");
        }
    }

    private static function tidy(ServerFiles $files, string $folder): void
    {
        $old = array_slice(self::all($files, $folder), self::MOST);
        $old === [] || $files->remove(...array_map(fn (array $one): string => "$folder/{$one['id']}.old", $old));
    }

    /** @return list<array{id: string, at: string}> the states before each change, the newest first */
    public static function all(ServerFiles $files, string $folder): array
    {
        $all = [];
        foreach (array_keys($files->in($folder)) as $name) {
            $id = substr((string) $name, 0, -4);
            if (str_ends_with((string) $name, '.old') && preg_match(self::STAMP, $id) === 1) {
                $all[] = ['id' => $id, 'at' => self::when($id)];
            }
        }
        rsort($all);

        return $all;
    }

    public static function when(string $stamp): string
    {
        return substr($stamp, 0, 10).'T'.str_replace('-', ':', substr($stamp, 11, 8)).'Z';
    }

    public static function text(ServerFiles $files, string $folder, string $id): string
    {
        throw_unless(preg_match(self::STAMP, $id) === 1, new Refused('gone', 404));

        return $files->text("$folder/$id.old") ?? throw new Refused('gone', 404);
    }
}
