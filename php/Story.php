<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/**
 * The game answers no questions; all it says stands in its log, once. The node keeps only the last hundred lines, so what they say is remembered here:
 * version, join code, who is on, which name belongs to which ID. The lines are matched the way logs of others show them (README, "What was not tried").
 */
final class Story
{
    /** So many people are remembered, the ones seen last. */
    private const int PEOPLE = 300;

    /** Not asked of the node more often, however many look at the page. */
    private const int EVERY = 5;

    /** What belongs to one run of the server and is forgotten with it. */
    private const array RUN = ['version' => null, 'code' => null, 'world' => null, 'ready' => false, 'count' => null, 'on' => [], 'saved' => null, 'day' => null, 'refused' => [], 'trouble' => null, 'hashes' => [], 'boot' => null, 'sockets' => [], 'open' => []];

    private const array REFUSED = ['password' => '/has wrong password/', 'version' => '/has incompatible version/', 'list' => '/is blacklisted or not in whitelist/', 'ticket' => '/has invalid session ticket/', 'full' => '/server is full/',
        'blocked' => '/is blocked by the server owner/', 'account' => '/were not authenticated/', 'platform' => '/disallowing crossplay/'];

    /**
     * Reads what is new and gives back everything known. With the server off only the people stay.
     *
     * @param  array{state: string, up: int, memory: int}|null  $now
     * @return array<string, mixed>
     */
    public static function look(Server $server, ?array $now = null): array
    {
        $console = new Console($server);
        $now ??= $console->now();
        $known = self::known($server);
        if ($now['state'] === 'offline') {
            return ['people' => $known['people'] ?? []] + self::RUN;
        }
        if (! Cache::add('valheim:read:'.$server->id, true, self::EVERY)) {
            return $known;
        }

        return Refused::locked('valheim:story:'.$server->id, 20, 5, function () use ($server, $console, $now): array {
            $known = self::known($server);
            $boot = time() - $now['up'];
            // Another start than the one this was read from: a new join code, and nobody is on yet.
            if ($known['boot'] !== null && $now['up'] > 0 && abs($known['boot'] - $boot) > 45) {
                $known = array_diff_key($known, self::RUN) + self::RUN;
            }
            $lines = $console->lines();
            $hashes = array_map(fn (string $line): string => hash('crc32b', $line), $lines);
            $new = count(Console::fresh($known['hashes'], $hashes));
            $after = self::tell($known, $new === 0 ? [] : array_slice($lines, -$new), time());
            $after['hashes'] = $hashes;
            $after['boot'] = $now['up'] > 0 ? $boot : $known['boot'];
            if ($after !== $known) {
                Seen::query()->updateOrCreate(['server_id' => $server->id], ['data' => $after]);
            }

            return $after;
        });
    }

    /** @return array<string, mixed> what was read last, without asking */
    public static function known(Server $server): array
    {
        return (Seen::query()->find($server->id)?->data ?? []) + self::RUN + ['people' => []];
    }

    /** A name for an ID, given by hand. */
    public static function call(Server $server, string $id, string $name): void
    {
        $name === '' || Refused::locked('valheim:story:'.$server->id, 20, 5, function () use ($server, $id, $name): void {
            $known = self::known($server);
            $known['people'][$id] = ['name' => $name, 'last' => $known['people'][$id]['last'] ?? null];
            Seen::query()->updateOrCreate(['server_id' => $server->id], ['data' => $known]);
        });
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  list<string>  $lines
     * @return array<string, mixed>
     */
    public static function tell(array $s, array $lines, int $time): array
    {
        foreach ($lines as $line) {
            // What a loader of mods and the game put in front: "[Info   : Unity Log] 12/28/2026 10:00:00: "
            $line = trim((string) preg_replace(['/^\[\w+\s*:[^\]]{1,60}\]\s?/', '~^\d\d/\d\d/\d{4} \d\d:\d\d:\d\d:\s?~'], '', $line));
            $s = self::one($s, $line, $time);
        }
        if (count($s['people']) > self::PEOPLE) {
            uasort($s['people'], fn (array $one, array $other): int => ($other['last'] ?? 0) <=> ($one['last'] ?? 0));
            $s['people'] = array_slice($s['people'], 0, self::PEOPLE, true);
        }

        return $s;
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private static function one(array $s, string $line, int $time): array
    {
        $id = '(?:[A-Za-z][A-Za-z0-9]{0,15}_)?[0-9A-Za-z]{3,64}';
        if (preg_match('/^Valheim version:\s*([\w.-]{1,30})/', $line, $part) === 1) {
            // The first thing it says: all before belongs to another run.
            return ['version' => $part[1]] + self::RUN + $s;
        }
        if (preg_match('/^(?:ZNet\.LoadWorld: .+ \((.+)\), save number \d+|Load world: .+ \((.+)\))$/', $line, $part) === 1) {
            $s['world'] = $part[2] ?? $part[1];
        } elseif (preg_match('/^Game server connected\b/', $line) === 1) {
            $s['ready'] = true;
        } elseif (preg_match('/^Session ".*" (?:registered with join code (\d{4,10})|with join code (\d{4,10}) .* is active with (\d+) player\(s\))$/', $line, $part) === 1) {
            $s['code'] = $part[2] ?? $part[1];
            $s = isset($part[3]) ? self::counted($s, (int) $part[3], $time) : $s;
        } elseif (preg_match('/^Player (?:joined|connection lost) server ".*" that has join code (\d{4,10}), now (\d+) player\(s\)$/', $line, $part) === 1) {
            $s['code'] = $part[1];
            $s = self::counted($s, (int) $part[2], $time);
        } elseif (preg_match("~^PlayFab socket with remote ID (?:playfab/)?([0-9A-F]{6,32}) received local Platform ID ($id)$~", $line, $part) === 1) {
            $s['sockets'][$part[1]] = $part[2];
            $s = self::came($s, $part[2]);
        } elseif (preg_match('~^Got handshake from client (?:playfab/)?(\w{6,32})$~', $line, $part) === 1) {
            // Without crossplay this is the Steam number itself.
            $s = preg_match('/^\d{17}$/D', $part[1]) === 1 ? self::came($s, $part[1]) : $s;
        } elseif (preg_match("/^Player history entry with index \d+:\s+(.{1,60}) \(($id), [0-9A-F]+\)$/u", $line, $part) === 1) {
            $s = self::named($s, $part[1], $part[2], $time);
        } elseif (preg_match('/^Got character ZDOID from (.{1,60}) : (-?\d+):(\d+)$/u', $line, $part) === 1) {
            // 0:0 is somebody who just died.
            $s = $part[2] === '0' ? $s : self::arrived($s, $part[1], $part[2], $time);
        } elseif (preg_match('/^Closing socket (\d{17})$/', $line, $part) === 1) {
            $s = self::left($s, fn (array $one): bool => $one['id'] === $part[1], $part[1], $time);
        } elseif (preg_match('/^Destroying abandoned non persistent zdo .*owner (-?\d+)/', $line, $part) === 1) {
            $s = self::left($s, fn (array $one): bool => $one['peer'] === $part[1], null, $time);
        } elseif (preg_match('/^(?:World saved \(|World save \(5\/5\) done)/', $line) === 1) {
            $s['saved'] = $time;
        } elseif (preg_match('/\bday:\s?(\d{1,6})\s+nextm/', $line, $part) === 1) {
            $s['day'] = (int) $part[1];
        } elseif (preg_match('/^Available space to current user: (\d+)\. Saving is blocked if below: (\d+) bytes\. Warnings are given if below: (\d+)/', $line, $part) === 1) {
            $s['trouble'] = (float) $part[1] < (float) $part[2] ? 'disk_full' : ((float) $part[1] < (float) $part[3] ? 'disk_low' : null);
        } elseif (stripos($line, 'Error bad password') === 0) {
            $s['trouble'] = 'password';
        } else {
            foreach (self::REFUSED as $why => $way) {
                if (preg_match($way, $line) === 1) {
                    preg_match('~Peer (?:playfab/)?(\w{6,32})~', $line, $part);
                    $who = $s['sockets'][$part[1] ?? ''] ?? (preg_match('/^\d{17}$/D', $part[1] ?? '') === 1 ? $part[1] : null);
                    $s['refused'] = array_slice([['why' => $why, 'id' => $who, 'at' => $time], ...$s['refused']], 0, 20);
                    $s['open'] = array_values(array_diff($s['open'], [$who]));
                    break;
                }
            }
        }

        return $s;
    }

    /** Somebody knocked whose name is not known yet. */
    private static function came(array $s, string $id): array
    {
        $s['open'] = array_slice(array_values(array_unique([...$s['open'], $id])), -20);

        return $s;
    }

    private static function named(array $s, string $name, string $id, int $time): array
    {
        $s['people'][$id] = ['name' => $name, 'last' => $time];
        if (isset($s['on'][$name])) {
            $s['on'][$name]['id'] = $id;
            $s['open'] = array_values(array_diff($s['open'], [$id]));
        }

        return $s;
    }

    private static function arrived(array $s, string $name, string $peer, int $time): array
    {
        if (isset($s['on'][$name]) && $s['on'][$name]['peer'] === $peer) {
            return $s;
        }
        // Whose name it is, is certain when the log named it, or with only one person at the door.
        $same = array_map(strval(...), array_keys(array_filter($s['people'], fn (array $one): bool => $one['name'] === $name)));
        $at = array_values(array_intersect($same, $s['open'])) ?: $s['open'];
        $id = count($at) === 1 ? $at[0] : null;
        $s['on'][$name] = ['id' => $id, 'peer' => $peer, 'since' => $time];

        return $id === null ? $s : self::named($s, $name, $id, $time);
    }

    /** @param \Closure(array<string, mixed>): bool $who */
    private static function left(array $s, \Closure $who, ?string $id, int $time): array
    {
        foreach ($s['on'] as $name => $one) {
            if ($who($one)) {
                $one['id'] === null || $s['people'][$one['id']] = ['name' => (string) $name, 'last' => $time];
                unset($s['on'][$name]);
            }
        }
        $s['open'] = array_values(array_diff($s['open'], [$id]));

        return $s;
    }

    /** The game's own number. When it says nobody, nobody is on, whatever was missed before. */
    private static function counted(array $s, int $count, int $time): array
    {
        $s['count'] = $count;

        return $count === 0 ? self::left($s, fn (): bool => true, null, $time) : $s;
    }

    /** How many are on. Null: the log did not say, and that is not the same as nobody. @param array<string, mixed> $s */
    public static function count(array $s): ?int
    {
        return $s['count'] ?? ($s['ready'] || $s['on'] !== [] ? count($s['on']) : null);
    }
}
