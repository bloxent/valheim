<?php

declare(strict_types=1);

namespace Valheim;

/** How the server is, said in sentences: a word for each, "checks.<word>" in every language. */
final class Checks
{
    /**
     * @param  array<string, mixed>  $story
     * @return list<array{word: string, level: string, about: array<string, string|int>, to: ?string}>
     */
    public static function find(Place $place, Sheet $sheet, string $state, array $story, bool $reads): array
    {
        $all = [];
        $say = function (string $word, string $level, array $about = [], ?string $to = null) use (&$all): void {
            $all[] = ['word' => $word, 'level' => $level, 'about' => $about, 'to' => $to];
        };
        $wrong = Sheet::password($sheet->raw('password'), $sheet->raw('name'), $sheet->world(), $sheet->on('public'));
        $wrong === null || $say($wrong, 'bad', [], 'settings');
        $wrong === null && $story['trouble'] === 'password' && $say('password_refused', 'bad', [], 'settings');
        $ports = $place->server->allocations->pluck('port')->map(fn (mixed $port): int => (int) $port)->all();
        $port = $sheet->raw('port');
        if ($port !== null && preg_match('/^\d{1,5}$/D', $port) === 1) {
            if (! in_array((int) $port, $ports, true)) {
                $say('port', 'bad', ['port' => (int) $port]);
            } elseif (! $sheet->on('crossplay') && ! in_array((int) $port + 1, $ports, true)) {
                $say('port_next', 'note', ['port' => (int) $port + 1]);
            }
        }
        // The game keeps the world only when it is asked to stop. Anything else than Ctrl+C loses what was not saved yet.
        $stop = (string) rescue(fn (): ?string => $place->server->egg->inherit_config_stop, '', false);
        $stop !== '' && ! in_array(strtoupper($stop), ['^C', 'SIGINT', '^^C'], true) && $say('stop', 'bad', ['name' => $stop]);
        in_array($story['trouble'], ['disk_low', 'disk_full'], true) && $say($story['trouble'], $story['trouble'] === 'disk_full' ? 'bad' : 'note', [], 'worlds');
        if ($state === 'running' && $story['world'] !== null && $story['world'] !== $sheet->world()) {
            $say('other_world', 'note', ['name' => $sheet->world()], 'worlds');
        }
        $sheet->raw('logfile') === null || $say('log_file', 'note');
        if (! $reads) {
            return $all;
        }
        try {
            $worlds = new Worlds($place, $sheet);
            if ($worlds->pieces($sheet->world()) === []) {
                $say($worlds->names() === [] ? 'no_world' : 'world_new', 'note', ['name' => $sheet->world()], 'worlds');
            }
            $invited = count(new People($place, 'permitted')->all());
            $invited === 0 || $say('only_invited', 'note', ['count' => $invited], 'players');
            $mods = new Mods($place);
            if ($mods->loader()['there'] && ! $place->command->loads()) {
                $say('loader_off', 'bad', [], 'mods');
            } elseif (! $mods->loader()['there'] && $mods->names('on') !== []) {
                $say('loader_gone', 'bad', [], 'mods');
            }
        } catch (Refused $problem) {
            $say($problem->getMessage() === 'outside' ? 'outside' : 'unreadable', 'bad');
        }

        return $all;
    }
}
