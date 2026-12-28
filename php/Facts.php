<?php

declare(strict_types=1);

namespace Valheim;

/**
 * The options the server program takes, as the makers' guide to dedicated servers lists them (see README). Whatever else stands in a start command is
 * not known here and is never touched.
 */
final class Facts
{
    /** Our name => how the program calls it. */
    public const array OPTIONS = ['name' => 'name', 'password' => 'password', 'public' => 'public', 'crossplay' => 'crossplay', 'port' => 'port', 'world' => 'world', 'saveinterval' => 'saveinterval',
        'backups' => 'backups', 'backupshort' => 'backupshort', 'backuplong' => 'backuplong', 'preset' => 'preset', 'savedir' => 'savedir', 'logfile' => 'logfile', 'instanceid' => 'instanceid'];

    public const array GROUPS = [
        'server' => ['name', 'password', 'public', 'crossplay', 'port'],
        'world' => ['world', 'saveinterval', 'backups', 'backupshort', 'backuplong'],
        'rules' => ['preset', 'combat', 'deathpenalty', 'resources', 'raids', 'portals', 'nobuildcost', 'playerevents', 'passivemobs', 'nomap'],
    ];

    /** After -modifier: which, and how much. */
    public const array MODIFIERS = ['combat' => ['veryeasy', 'easy', 'hard', 'veryhard'], 'deathpenalty' => ['casual', 'veryeasy', 'easy', 'hard', 'hardcore'], 'resources' => ['muchless', 'less', 'more', 'muchmore', 'most'],
        'raids' => ['none', 'muchless', 'less', 'more', 'muchmore'], 'portals' => ['casual', 'hard', 'veryhard']];

    /** After -setkey. */
    public const array KEYS = ['nobuildcost', 'playerevents', 'passivemobs', 'nomap'];

    public const array PRESETS = ['normal', 'casual', 'easy', 'hard', 'hardcore', 'immersive', 'hammer'];

    /** Least, most, usual. Seconds, but for the number of backups. */
    public const array NUMBERS = ['saveinterval' => [60, 86_400, 1800], 'backups' => [0, 100, 4], 'backupshort' => [300, 604_800, 7200], 'backuplong' => [300, 2_592_000, 43_200]];

    /** Changed here, this page, the panel and the game would look in different places. */
    public const array SHUT = ['port', 'savedir', 'logfile', 'instanceid'];

    public const string WORLD = 'Dedicated';

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    public static function rule(string $id): bool
    {
        return in_array($id, self::GROUPS['rules'], true);
    }

    public static function kind(string $id): string
    {
        return match (true) {
            $id === 'password' => 'secret',
            $id === 'preset', isset(self::MODIFIERS[$id]) => 'choice',
            isset(self::NUMBERS[$id]), $id === 'port' => 'whole',
            in_array($id, ['public', 'crossplay', ...self::KEYS], true) => 'switch',
            default => 'text',
        };
    }

    /** @return list<string> "" is: not said, so the preset or the game decides */
    public static function choices(string $id): array
    {
        return ['', ...($id === 'preset' ? self::PRESETS : self::MODIFIERS[$id])];
    }
}
