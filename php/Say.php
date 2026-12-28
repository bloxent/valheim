<?php

declare(strict_types=1);

namespace Valheim;

use Pterodactyl\Models\Server;

/** What people hear through Zrzur Bot, and the names people give. */
final class Say
{
    public static function clean(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\s\x{fffe}\x{ffff}]+/u', ' ', mb_scrub($text))), 0, 60);
    }

    /** @param array<string, string|int> $facts */
    public static function event(string $kind, Server $server, array $facts = []): void
    {
        $facts += ['server' => $server->name];
        $url = url("/server/{$server->uuidShort}/valheim");
        if ($server->user !== null) {
            Zrzur::person($server->user, $kind, $facts, $url);
        }
        Zrzur::event($kind, $server, $facts, $url);
    }
}
