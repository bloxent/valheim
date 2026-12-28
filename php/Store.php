<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Support\Facades\Cache;
use Throwable;

/** Thunderstore, where mods for Valheim are published. Its public pages for programs need no key; only its own hosts are ever asked. */
final class Store
{
    private const string HOME = 'https://thunderstore.io';

    public const array HOSTS = ['thunderstore.io', 'ccdn.thunderstore.io', 'gcdn.thunderstore.io'];

    public const string VERSION = '/^\d{1,6}\.\d{1,6}\.\d{1,8}$/D';

    public const string WORD = '/^[A-Za-z0-9_]{1,128}$/D';

    public const string LOADER = 'denikson-BepInExPack_Valheim';

    private const array ORDERS = ['popular' => 'most-downloaded', 'updated' => 'last-updated', 'new' => 'newest'];

    /** Programs for a player's own computer, and the loader, which has a place of its own on the page. */
    private const array NOT_MODS = ['ebkr-r2modman', 'Kesomannen-GaleModManager', self::LOADER];

    private const int MOST = 60;

    private const int LARGEST = 500_000_000;

    /** "Owner-Name-1.2.3" or "Owner-Name". @return array{string, string, ?string}|null */
    public static function named(string $full): ?array
    {
        return preg_match('/^([A-Za-z0-9_]{1,128})-([A-Za-z0-9_]{1,128})(?:-(\d{1,6}\.\d{1,6}\.\d{1,8}))?$/D', $full, $part) === 1 ? [$part[1], $part[2], $part[3] ?? null] : null;
    }

    /** @return array<string, mixed>|list<mixed> */
    private static function ask(string $path, int $keep = 600): array
    {
        $key = 'valheim:store:'.md5($path);
        $known = Cache::get($key);
        if (is_array($known)) {
            return $known;
        }
        try {
            $answer = Outside::to(self::HOME.$path, 12)->withOptions(['progress' => function (mixed $all, mixed $now): void {
                throw_if($now > 8_000_000, new Refused('store', 422));
            }])->acceptJson()->get(self::HOME.$path);
        } catch (Throwable) {
            throw new Refused('store', 422);
        }
        throw_if($answer->status() === 404, new Refused('store_gone', 404));
        $found = $answer->successful() ? json_decode($answer->body(), true, 24) : null;
        throw_unless(is_array($found), new Refused('store', 422));
        Cache::put($key, $found, $keep);

        return $found;
    }

    /** @return array{count: int, results: list<array<string, mixed>>, more: bool} */
    public static function search(string $words, int $page, string $order): array
    {
        $found = self::ask('/api/cyberstorm/listing/valheim/?'.http_build_query(['q' => $words, 'page' => $page, 'ordering' => self::ORDERS[$order] ?? self::ORDERS['popular']]));
        $all = [];
        foreach (is_array($found['results'] ?? null) ? $found['results'] : [] as $one) {
            [$owner, $name] = [$one['namespace'] ?? null, $one['name'] ?? null];
            if (! is_string($owner) || ! is_string($name) || self::named("$owner-$name") === null || in_array("$owner-$name", self::NOT_MODS, true) || ($one['is_nsfw'] ?? false)) {
                continue;
            }
            $sides = array_map(fn (mixed $category): string => is_array($category) ? (string) ($category['name'] ?? '') : (string) $category, is_array($one['categories'] ?? null) ? $one['categories'] : []);
            $all[] = ['owner' => $owner, 'name' => $name, 'about' => self::plain($one['description'] ?? '', 300), 'downloads' => (int) ($one['download_count'] ?? 0), 'updated' => self::plain($one['last_updated'] ?? '', 40), 'size' => (int) ($one['size'] ?? 0),
                'old' => (bool) ($one['is_deprecated'] ?? false), 'sides' => self::sides($sides)];
        }

        return ['count' => (int) ($found['count'] ?? count($all)), 'results' => $all, 'more' => ($found['next'] ?? null) !== null];
    }

    private static function plain(mixed $text, int $most): string
    {
        return is_string($text) ? mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', mb_scrub($text))), 0, $most) : '';
    }

    /** Who needs it, as its maker marked it. Null: not marked. @param list<string> $marks */
    private static function sides(array $marks): ?string
    {
        $server = in_array('Server-side', $marks, true);
        $client = in_array('Client-side', $marks, true);

        return $server && $client ? 'both' : ($server ? 'server' : ($client ? 'client' : null));
    }

    /** The newest version. @return array{owner: string, name: string, version: string, needs: list<string>, old: bool, sides: ?string, about: string, page: string} */
    public static function about(string $owner, string $name): array
    {
        throw_unless(preg_match(self::WORD, $owner) === 1 && preg_match(self::WORD, $name) === 1, new Refused('store_gone', 404));
        $found = self::ask("/api/experimental/package/$owner/$name/");
        $marks = [];
        foreach (is_array($found['community_listings'] ?? null) ? $found['community_listings'] : [] as $one) {
            ($one['community'] ?? '') === 'valheim' && $marks = [...$marks, ...array_filter((array) ($one['categories'] ?? []), is_string(...))];
        }

        return self::version($owner, $name, $found['latest'] ?? null) + ['old' => (bool) ($found['is_deprecated'] ?? false), 'sides' => self::sides($marks)];
    }

    /** @return array{owner: string, name: string, version: string, needs: list<string>, about: string, page: string} */
    private static function version(string $owner, string $name, mixed $one): array
    {
        $version = is_array($one) && is_string($one['version_number'] ?? null) && preg_match(self::VERSION, $one['version_number']) === 1 ? $one['version_number'] : throw new Refused('store', 422);

        return ['owner' => $owner, 'name' => $name, 'version' => $version, 'needs' => array_values(array_filter(is_array($one['dependencies'] ?? null) ? $one['dependencies'] : [], fn (mixed $need): bool => is_string($need) && self::named($need) !== null)),
            'about' => self::plain($one['description'] ?? '', 500), 'page' => self::HOME."/c/valheim/p/$owner/$name/"];
    }

    /** @return list<array{version: string, at: string}> */
    public static function versions(string $owner, string $name): array
    {
        throw_unless(preg_match(self::WORD, $owner) === 1 && preg_match(self::WORD, $name) === 1, new Refused('store_gone', 404));
        $all = [];
        foreach (self::ask("/api/cyberstorm/package/$owner/$name/versions/") as $one) {
            if (is_array($one) && is_string($one['version_number'] ?? null) && preg_match(self::VERSION, $one['version_number']) === 1) {
                $all[] = ['version' => $one['version_number'], 'at' => self::plain($one['datetime_created'] ?? '', 40)];
            }
        }
        usort($all, fn (array $one, array $other): int => version_compare($other['version'], $one['version']));

        return array_slice($all, 0, 40);
    }

    /**
     * A mod with all it needs, what is needed first. Of what is needed the newest version is taken: it has to fit the game of today.
     *
     * @return list<array{owner: string, name: string, version: string, sides: ?string, old: bool}>
     */
    public static function tree(string $owner, string $name, ?string $version): array
    {
        $done = [];
        $end = microtime(true) + 45;
        $walk = function (string $owner, string $name, ?string $version) use (&$walk, &$done, $end): void {
            if (array_key_exists("$owner-$name", $done)) {
                return;
            }
            throw_if(count($done) >= self::MOST, new Refused('too_many', 422));
            throw_if(microtime(true) > $end, new Refused('store', 422));
            $done["$owner-$name"] = null;
            $about = self::about($owner, $name);
            if ($version !== null && $version !== $about['version']) {
                $about = self::version($owner, $name, self::ask("/api/experimental/package/$owner/$name/$version/")) + $about;
            }
            foreach ($about['needs'] as $need) {
                [$other, $called] = self::named($need);
                $walk($other, $called, null);
            }
            // Again at the end, so that what it needs stands before it.
            unset($done["$owner-$name"]);
            $done["$owner-$name"] = ['owner' => $owner, 'name' => $name, 'version' => $about['version'], 'sides' => $about['sides'], 'old' => $about['old']];
        };
        $walk($owner, $name, $version);

        return array_values(array_filter($done));
    }

    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass']) && ($parts['port'] ?? 443) === 443
            && in_array(strtolower($parts['host'] ?? ''), self::HOSTS, true) && preg_match('/[\x00-\x20\x7f\\\\]/', $url) !== 1;
    }

    /** Where the archive of a version really lies. Every step of a redirect has to lead to one of the hosts. @return array{url: string, size: int} */
    public static function file(string $owner, string $name, string $version, int $room): array
    {
        throw_unless(self::named("$owner-$name-$version") !== null, new Refused('store_gone', 404));
        $url = self::HOME."/package/download/$owner/$name/$version/";
        for ($step = 0; $step < 5; $step++) {
            throw_unless(self::allowed($url), new Refused('store', 422));
            try {
                $answer = Outside::to($url)->head($url);
            } catch (Throwable) {
                throw new Refused('store', 422);
            }
            if ($answer->redirect()) {
                $to = $answer->header('Location');
                $url = str_starts_with($to, '/') && ! str_starts_with($to, '//') ? 'https://'.parse_url($url, PHP_URL_HOST).$to : $to;

                continue;
            }
            throw_if($answer->status() === 404, new Refused('store_gone', 404));
            $size = (int) $answer->header('Content-Length');
            throw_unless($answer->successful() && $size > 0, new Refused('store', 422));
            throw_if($size > min(self::LARGEST, $room), new Refused('fetch_large', 422));

            return ['url' => $url, 'size' => $size];
        }
        throw new Refused('store', 422);
    }
}
