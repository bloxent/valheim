<?php

declare(strict_types=1);

namespace Valheim;

use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

/** Reads what the server prints. The game itself takes no commands there. */
final readonly class Console
{
    /** The node gives no more than this. */
    private const int LINES = 100;

    public function __construct(private Server $server) {}

    public function state(): string
    {
        return $this->now()['state'];
    }

    /** @return array{state: string, up: int, memory: int} up: seconds since the start, memory: megabytes */
    public function now(): array
    {
        $details = (array) json_decode((string) json_encode(Daemon::server($this->server)->details()), true);
        $state = $details['state'] ?? null;
        // Files of a world move only while it is off, so no answer never counts as off.
        throw_unless(is_string($state) && $state !== '', \RuntimeException::class, 'The node did not say how the server is.');

        return ['state' => $state, 'up' => intdiv((int) ($details['utilization']['uptime'] ?? 0), 1000), 'memory' => (int) round((int) ($details['utilization']['memory_bytes'] ?? 0) / 1_048_576)];
    }

    /** @return list<string> the oldest first, without colours and signs nobody sees */
    public function lines(): array
    {
        return array_values(array_map(
            fn (mixed $line): string => mb_substr(mb_scrub((string) preg_replace('/\e\][^\x07\e]*(?:\x07|\e\\\\)|\e\[[0-9;?]*[A-Za-z]|[\x00-\x08\x0b-\x1f]/', '', (string) $line)), 0, 500),
            Daemon::server($this->server)->logs(self::LINES),
        ));
    }

    /**
     * The lines of the second look that were not in the first.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<string>
     */
    public static function fresh(array $before, array $after): array
    {
        for ($shift = 0; $shift < count($before); $shift++) {
            $kept = count($before) - $shift;
            if ($kept <= count($after) && array_slice($before, $shift) === array_slice($after, 0, $kept)) {
                return array_slice($after, $kept);
            }
        }

        return $after;
    }
}
