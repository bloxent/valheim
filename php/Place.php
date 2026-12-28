<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** Whether a server runs Valheim, and where on it things lie. Paths are seen from the root of the server, without a slash in front. */
final class Place
{
    /** Where the Linux program keeps worlds and lists when nothing else is said. */
    private const string HOME = '.config/unity3d/IronGate/Valheim';

    public readonly Command $command;

    private function __construct(public readonly Server $server, public readonly ServerFiles $files)
    {
        $this->command = Command::of($server);
    }

    public static function fits(Server $server): bool
    {
        $chosen = array_filter(array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), (array) (new ExtensionSettings('valheim')->get('eggs') ?? [])));
        if ($chosen !== []) {
            return in_array(mb_strtolower($server->egg->name), $chosen, true);
        }

        return preg_match('/valheim_server/i', $server->startup) === 1 || preg_match('/\bvalheim\b/i', $server->egg->name) === 1
            // The number of the program at Steam. The menu asks this for every server, so an egg is only looked at now and then.
            || Cache::remember('valheim:egg:'.$server->egg_id, 600, fn (): bool => $server->egg->variables()->where('default_value', '896660')->exists());
    }

    public static function of(Server $server, ?ServerFiles $files = null): self
    {
        throw_unless(self::fits($server), new Refused('game', 404));

        return new self($server, $files ?? new ServerFiles($server));
    }

    /** A folder as the game names it, seen from the root of the server. Null: nothing named, or outside of the server. */
    public static function inside(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path));
        $path = (string) preg_replace('~^(?:/home/container/|/mnt/server/|(?:\./)+)~', '', $path);
        $path = rtrim($path, '/');

        return $path === '' || $path[0] === '/' || preg_match('~[\x00-\x1f]|^[A-Za-z]:|(^|/)\.\.?(/|$)|//~', $path) === 1 || str_starts_with($path, ServerFiles::OURS) ? null : $path;
    }

    /** The folder with the worlds and the three lists. */
    public function home(): string
    {
        $said = $this->command->value('savedir');

        return $said === null || $said === '' ? self::HOME : self::inside($said) ?? throw new Refused('outside');
    }

    public function worlds(): string
    {
        return $this->home().'/worlds_local';
    }
}
