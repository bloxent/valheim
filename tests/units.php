<?php

// What needs no server: the start command, the log, seeds, names, the settings files of mods, addresses. tests/run.sh runs it inside the panel.
declare(strict_types=1);

use Valheim\Cfg;
use Valheim\Command;
use Valheim\Console;
use Valheim\Facts;
use Valheim\Keep;
use Valheim\Mods;
use Valheim\Outside;
use Valheim\People;
use Valheim\Place;
use Valheim\Plan;
use Valheim\Refused;
use Valheim\Say;
use Valheim\Seed;
use Valheim\Sheet;
use Valheim\Store;
use Valheim\Story;
use Valheim\Worlds;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Valheim\\') && is_file($file = __DIR__.'/../php/'.substr($class, 8).'.php')) {
        require $file;
    }
}, true, true);
require __DIR__.'/made.php';

$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".var_export($want, true).', got '.var_export($got, true)."\n";
    }
};
$stop = function (callable $do): ?string {
    try {
        $do();
    } catch (Refused $problem) {
        return $problem->getMessage();
    }

    return null;
};

// The start command: only our own options are found, wherever they stand
$scan = fn (string $line): array => array_map(fn (array $one): array => [$one['raw'], $one['bound'], $one['unclear']], Command::scan($line)[0]);
$usual = './valheim_server.x86_64 -nographics -batchmode -name "{{SERVER_NAME}}" -port {{SERVER_PORT}} -world "{{WORLD}}" -password "{{PASSWORD}}" -public {{PUBLIC_SERVER}} $( [[ {{ENABLE_CROSSPLAY}} -eq 1 ]] && echo " -crossplay ") > >(sed -uE "{{CONSOLE_FILTER}}")';
$found = $scan($usual);
$is('the usual egg', ['{{SERVER_NAME}}', '{{SERVER_PORT}}', '{{WORLD}}', '{{PASSWORD}}', '{{PUBLIC_SERVER}}'], array_map(fn (string $id): ?string => $found[$id][0] ?? null, ['name', 'port', 'world', 'password', 'public']));
$is('crossplay by a question', [null, 'ENABLE_CROSSPLAY', false], $found['crossplay'] ?? null);
$is('nothing else', ['crossplay', 'name', 'password', 'port', 'public', 'world'], (function () use ($found): array {
    $names = array_keys($found);
    sort($names);

    return $names;
})());
$before = $scan('export NAME="x -name wrong"; ./start -world Wrong; ./valheim_server.x86_64 -name Right');
$is('only what stands behind the program', [['Right', null, false], false], [$before['name'], isset($before['world'])]);
$is('nothing behind the pipe', false, isset($scan('./valheim_server.x86_64 -name a | tee -world b')['world']));
$is('rules', [['hard', null, false], ['veryhard', null, false], ['none', null, false], ['1', null, false], ['1', null, false]], array_map(fn (string $id): ?array => $scan('./valheim_server.x86_64 -preset Hard -modifier Combat VeryHard -modifier raids none -setkey nomap -crossplay')[$id] ?? null, ['preset', 'combat', 'raids', 'nomap', 'crossplay']) === [['Hard', null, false], ['veryhard', null, false], ['none', null, false], ['1', null, false], ['1', null, false]] ? [['hard', null, false], ['veryhard', null, false], ['none', null, false], ['1', null, false], ['1', null, false]] : 'other');
$is('a question nobody understands', true, $scan('./valheim_server.x86_64 $( [ -f x ] && echo "-crossplay" || true )')['crossplay'][2] ?? null);
$is('a key we do not know', [], $scan('./valheim_server.x86_64 -setkey fire -modifier luck much -other 1'));
$is('variables that stand alone', ['EXTRA_ARGS'], Command::scan('./valheim_server.x86_64 -name "{{A}}" {{EXTRA_ARGS}}')[1]);
$is('an option at the end', ['', null, false], $scan('./valheim_server.x86_64 -name')['name']);
$is('single signs', 'a b', $scan("./valheim_server.x86_64 -name 'a b'")['name'][0]);

// Commands others write: quotation marks around the program, its name in other places, a shell inside a shell, two calls
$names = fn (string $line): array => array_map(fn (array $one): ?string => $one[0], array_intersect_key($scan($line), ['name' => 0, 'world' => 0]));
foreach (['"./valheim_server.x86_64" -name "A b" -world "W"', "'./valheim_server.x86_64' -name \"A b\" -world \"W\"", 'chmod +x ./valheim_server.x86_64; ./valheim_server.x86_64 -name "A b" -world "W" -logfile /x/valheim_server.log', './valheim_server.x86_64 -name "A b" -world W | tee valheim_server.log',
    "bash -c './valheim_server.x86_64 -name \"A b\" -world \"W\"'", './start.sh -name "A b" -world W'] as $line) {
    $is("read: $line", ['name' => 'A b', 'world' => 'W'], $names($line));
}
$is('where the program ends', [25, 24, null], [Command::scan('"./valheim_server.x86_64" -name a')[2], Command::scan('./valheim_server.x86_64  {{A}}')[2] + 1, Command::scan('./start.sh -name a')[2]]);
foreach (['bash -c "./valheim_server.x86_64 -name \"A b\" -world W"', 'if [ $X ]; then ./valheim_server.x86_64 -name A -crossplay; else ./valheim_server.x86_64 -name A; fi'] as $line) {
    $is("not touched: $line", [true, null], [$scan($line)['name'][2] ?? null, Command::scan($line)[2]]);
}
$is('a question for "true"', ['true', '1'], [Command::scan('./valheim_server.x86_64 $( [[ "{{C}}" == "true" ]] && echo "-crossplay" )')[0]['crossplay']['yes'] ?? null, Command::scan($usual)[0]['crossplay']['yes'] ?? null]);
$is('a variable between quotation marks', [true, false, false, true, true], [Command::covered('-name "{{N}}" -world "x {{N}}"', 'N'), Command::covered('echo {{N}}; ./x -name "{{N}}"', 'N'), Command::covered('echo "a" ${N} "b"', 'N'), Command::covered('echo "it\'s \\" {{N}}" $NO', 'N'), Command::covered("echo '{{ N }}'", 'N')]);

// The password the game refuses
$is('passwords', ['password_short', 'password_inside', 'password_inside', null, null], [Sheet::password('abcd', 'x', 'y'), Sheet::password('hello', 'say hello', 'y'), Sheet::password('world', 'x', 'my world'), Sheet::password('Hello', 'say hello', 'y'), Sheet::password(null, 'x', 'y')]);
$is('none at all', ['password_short', null, 'password_short'], [Sheet::password('', 'x', 'y'), Sheet::password('', 'x', 'y', false), Sheet::password('abc', 'x', 'y', false)]);

// The log
$none = ['version' => null, 'code' => null, 'world' => null, 'ready' => false, 'count' => null, 'on' => [], 'saved' => null, 'day' => null, 'refused' => [], 'trouble' => null, 'hashes' => [], 'boot' => null, 'sockets' => [], 'open' => [], 'people' => []];
$tell = fn (array $lines, ?array $from = null): array => Story::tell($from ?? $none, $lines, 1000);
$s = $tell(['12/28/2026 10:00:00: Valheim version: 1.0.12 (network version 40)', '12/28/2026 10:00:01: Load world: Midgard (Midgard)', '12/28/2026 10:00:02: Game server connected', '12/28/2026 10:00:03: Session "My Server" registered with join code 123456']);
$is('a start', ['1.0.12', 'Midgard', true, '123456', 0], [$s['version'], $s['world'], $s['ready'], $s['code'], Story::count($s)]);
$s = $tell(['[Info   : Unity Log] 12/28/2026 10:01:00: PlayFab socket with remote ID playfab/A1B2C3D4E5 received local Platform ID Steam_76561198000000001', '[Info   : Unity Log] 12/28/2026 10:01:01: Player joined server "My Server" that has join code 123456, now 1 player(s)',
    '[Info   : Unity Log] 12/28/2026 10:01:05: Player history entry with index 0:  Astrid B (Steam_76561198000000001, A1B2C3)', '[Info   : Unity Log] 12/28/2026 10:01:06: Got character ZDOID from Astrid B : 12345:1'], $s);
$is('somebody comes', [1, 'Steam_76561198000000001', 'Astrid B'], [Story::count($s), $s['on']['Astrid B']['id'] ?? null, $s['people']['Steam_76561198000000001']['name'] ?? null]);
$is('somebody dies', 1, count($tell(['Got character ZDOID from Astrid B : 0:0'], $s)['on']));
$left = $tell(['12/28/2026 10:09:00: Player connection lost server "My Server" that has join code 123456, now 0 player(s)'], $s);
$is('and goes', [0, [], 'Astrid B'], [Story::count($left), $left['on'], $left['people']['Steam_76561198000000001']['name']]);
$steam = $tell(['Got handshake from client 76561198000000002', 'Got character ZDOID from Björn : 777:3']);
$is('without crossplay', '76561198000000002', $steam['on']['Björn']['id'] ?? null);
$is('gone by the socket', [], $tell(['Closing socket 76561198000000002'], $steam)['on']);
$is('gone by what was left', [], $tell(['Destroying abandoned non persistent zdo 777:3 owner 777'], $steam)['on']);
$two = $tell(['Got handshake from client 76561198000000003', 'Got handshake from client 76561198000000004', 'Got character ZDOID from One : 5:1', 'Got character ZDOID from Two : 6:1']);
$is('two at once are not guessed', [null, null], [$two['on']['One']['id'] ?? null, $two['on']['Two']['id'] ?? null]);
foreach (['password' => 'Peer 76561198000000005 has wrong password', 'version' => 'Peer 76561198000000005 has incompatible version, mine:1 remote:2', 'list' => 'Player A : 76561198000000005 is blacklisted or not in whitelist.', 'ticket' => 'Peer 76561198000000005 has invalid session ticket', 'full' => 'Peer 76561198000000005 disconnected due to server is full'] as $why => $line) {
    $is("refused: $why", $why, $tell(["12/28/2026 10:00:00: $line"])['refused'][0]['why'] ?? null);
}
$is('who had the wrong word', '76561198000000005', $tell(['Peer 76561198000000005 has wrong password'])['refused'][0]['id']);
$is('no more than twenty', 20, count($tell(array_fill(0, 50, 'Peer 76561198000000005 has wrong password'))['refused']));
$is('the day and the save', [14, 1000], [($d = $tell(['Time 25200.5, day:14    nextm:27000  skipspeed:150', 'World saved ( 120.5ms )']))['day'], $d['saved']]);
$is('the disk', ['disk_full', 'disk_low', null], array_map(fn (int $free): ?string => $tell(["Available space to current user: $free. Saving is blocked if below: 1000 bytes. Warnings are given if below: 5000"])['trouble'], [500, 2000, 9000]));
$is('a name with wild signs', ['<b>x</b>'], array_keys($tell(['Got character ZDOID from <b>x</b> : 5:1'])['on']));
$is('what a player writes is no line of the game', 0, count($tell(['12/28/2026 10:00:00: Say: Got character ZDOID from Fake : 5:1'])['on']));
$many = $none;
$many['people'] = array_combine(array_map(fn (int $n): string => 'Steam_'.(76561198000000000 + $n), range(1, 400)), array_map(fn (int $n): array => ['name' => "P$n", 'last' => $n], range(1, 400)));
$is('the last three hundred', [300, 'P400'], [count($m = $tell(['x'], $many)['people']), reset($m)['name']]);
$is('what is new', [['c'], ['x', 'y'], [], ['b']], [Console::fresh(['a', 'b'], ['a', 'b', 'c']), Console::fresh(['a'], ['x', 'y']), Console::fresh(['a'], ['a']), Console::fresh(['z', 'a'], ['a', 'b'])]);

// Seeds, against numbers and a file from real worlds others published
foreach (['tKqGBzNgfA' => -1132280621, 'vnzWCsnImq' => 829561724, 'mECisvvbCq' => -734585943, 'BK4rEVSHkd' => 1208100172] as $word => $number) {
    $is("seed $word", $number, Seed::number($word));
}
$real = hex2bin('2a0000001a0000000a').'servertest'.hex2bin('0a').'tKqGBzNgfA'.hex2bin('d3c482bc56a1db020000000001000000');
$is('a real file', bin2hex($real), bin2hex(Seed::file('servertest', 'tKqGBzNgfA', 0x02DBA156, 1)));
$is('and read', ['name' => 'servertest', 'seed' => 'tKqGBzNgfA'], Seed::read($real));
$is('our own', ['name' => 'Größe 1', 'seed' => 'abc'], Seed::read(Seed::file('Größe 1', 'abc')));
$is('no such file', [null, null, null], array_map(Seed::read(...), ['', 'short', str_repeat("\xff", 60)]));
$is('words for a seed', [1, 0, 0, 0], array_map(fn (string $word): int => preg_match(Seed::WORD, $word), ['Abc123', '', 'a b', 'abcdefghijk']));

// Names of worlds, of mods and of files
$is('worlds', array_fill(0, 3, true), array_map(Worlds::named(...), ['Midgard', 'Größe 1', 'my_world-2']));
$is('no worlds', array_fill(0, 9, false), array_map(Worlds::named(...), ['', '..', '../x', 'a/b', '.hidden', "a\nb", 'a"b', '-x', 'a ']));
$is('new ones', [1, 1, 0, 0, 0, 0], array_map(fn (string $name): int => preg_match(Worlds::NEW, $name), ['Midgard', 'A b-2', 'a.b', 'a$(id)', '-a', str_repeat('a', 41)]));
$is('backups of the game', [true, true, false, false], array_map(Worlds::backup(...), ['X_backup_auto-20260128-101500', 'X_backup_20260128101500', 'X_backup_auto-20269928-101500', 'X_backup']));
$is('mods', [true, true, false, false, false], array_map(Mods::named(...), ['Owner-Name', 'A.dll', '..', 'a/b', '.x']));
$is('ids of mods', [null, 'gone', 'gone', 'gone'], [$stop(fn () => Mods::parts('on/A')), $stop(fn () => Mods::parts('on/..')), $stop(fn () => Mods::parts('off/a/b')), $stop(fn () => Mods::parts('x/A'))]);
$is('archives', [true, false, false, false, false], array_map(Mods::archive(...), ['a (1).zip', 'a.tar', '../a.zip', '.zip', 'a/b.zip']));
$is('settings files', [true, true, false, false, false, false], array_map(Mods::config(...), ['a.b.cfg', 'dir/a.cfg', 'a.txt', '../a.cfg', 'a/b/c.cfg', '/a.cfg']));
$is('people', [1, 1, 1, 1, 0, 0, 0], array_map(fn (string $id): int => preg_match(People::ID, $id), ['Steam_76561198000000001', '76561198000000001', 'Xbox_2535400000000000', 'PlayFab_A1B2C3D4E5F60718', '123', "Steam_1\n2", 'Steam 1']));
$is('the same person', [true, false], [People::same('76561198000000001', 'Steam_76561198000000001'), People::same('Xbox_1234', 'Steam_1234')]);
$is('folders', ['.config/x', 'data/v', null, null, null, null], array_map(Place::inside(...), ['/home/container/.config/x/', './data/v', '/etc', '../x', 'a/../../b', '.valheim/x']));
$is('stamps', [1, 0], [preg_match(Keep::STAMP, Keep::stamp()), preg_match(Keep::STAMP, '../x')]);
$is('clean words', false, str_contains(Say::clean("a\u{202e}b\nc"), "\n") || str_contains(Say::clean("a\u{202e}b"), "\u{202e}"));

// The settings of a mod
$cfg = new Cfg(CFG);
$rows = array_column($cfg->rows, null, 'key');
$is('rows', ['Enabled' => 'switch', 'Factor' => 'number', 'Mode' => 'choice', 'WebhookUrl' => 'secret', 'Count' => 'whole', 'Some' => 'text'], array_map(fn (array $row): string => $row['kind'], $rows));
$is('what is said about them', ['General', 'Whether it does anything at all.', 'true', 0.0, 10.0, ['Soft', 'Loud'], 'A, B, C'], [$rows['Enabled']['section'], $rows['Enabled']['about'], $rows['Enabled']['usual'], $rows['Factor']['min'], $rows['Factor']['max'], $rows['Mode']['choices'], $rows['Some']['some']]);
$is('a hidden one stays here', false, str_contains((string) json_encode($cfg->shown()), 'hidden'));
$id = fn (string $key): int => (int) array_find_key($cfg->rows, fn (array $row): bool => $row['key'] === $key);
$is('only the one line', str_replace('Factor = 2', 'Factor = 3.5', CFG), $cfg->with([$id('Factor') => '3.5']));
$is('and an equals sign in it', true, str_contains($cfg->with([$id('WebhookUrl') => 'a=b=c']), "WebhookUrl = a=b=c\r\n"));
foreach ([['Enabled', 'yes'], ['Factor', '11'], ['Factor', '1e3'], ['Mode', 'Wild'], ['Count', '1.5'], ['Some', "a\nb"], ['Some', "a\u{2028}b"], ['Count', '']] as [$key, $bad]) {
    $is("not $key ".json_encode($bad), true, in_array($stop(fn () => $cfg->with([$id($key) => $bad])), ['value_of', 'range'], true));
}
$is('no such line', 'unknown', $stop(fn () => $cfg->with([0 => 'x'])));
$is('no text', 'value_of', $stop(fn () => $cfg->with([$id('Some') => ['x']])));

// Thunderstore
$is('full names', [['denikson', 'BepInExPack_Valheim', '5.4.2333'], ['A', 'B', null], null, null], [Store::named('denikson-BepInExPack_Valheim-5.4.2333'), Store::named('A-B'), Store::named('A-B-1.2'), Store::named('../A-B')]);
$is('hosts', [true, true, false, false, false, false, false, false], array_map(Store::allowed(...), ['https://thunderstore.io/x', 'https://gcdn.thunderstore.io/x', 'http://thunderstore.io/x', 'https://evil.test/x', 'https://thunderstore.io@evil.test/', 'https://thunderstore.io:22/', 'https://thunderstore.io.evil.test/', "https://thunderstore.io/a\nb"]));
$is('addresses inside', array_fill(0, 7, false), array_map(Outside::isPublic(...), ['127.0.0.1', '10.0.0.1', '169.254.169.254', '::1', '::ffff:10.0.0.1', 'fd00::1', '224.0.0.1']));
$is('addresses outside', [true, true], array_map(Outside::isPublic(...), ['1.1.1.1', '2606:4700::1']));

// The next restart
$at = fn (string $time, string $zone = 'UTC'): int => (new DateTimeImmutable($time, new DateTimeZone($zone)))->getTimestamp();
$is('today', $at('2026-12-28 12:00'), Plan::next(['05:00', '12:00'], [1], 'UTC', $at('2026-12-28 06:00')));
$is('next week', $at('2027-01-04 05:00'), Plan::next(['05:00'], [1], 'UTC', $at('2026-12-28 05:00')));
$is('the clocks change', $at('2026-10-25 05:00', 'Europe/Berlin'), Plan::next(['05:00'], [7], 'Europe/Berlin', $at('2026-10-24 12:00', 'Europe/Berlin')));
$is('no day', null, Plan::next(['05:00'], [], 'UTC', 0));

// Every value the page knows has a word in every language
foreach (['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans', 'zh'] as $lang) {
    $words = require __DIR__."/../resources/lang/$lang/ui.php";
    $want = [...array_map(fn (string $id): string => "set.$id", Facts::all()), ...array_map(fn (string $id): string => "help.$id", Facts::all()), ...array_map(fn (string $one): string => "choice.preset_$one", Facts::PRESETS)];
    foreach (Facts::MODIFIERS as $kind => $all) {
        $want = [...$want, ...array_map(fn (string $one): string => "choice.{$kind}_$one", $all)];
    }
    // Every reason a refusal can give.
    foreach (glob(__DIR__.'/../php/*.php') as $file) {
        preg_match_all("/new Refused\('(\w+)'/", (string) file_get_contents($file), $some);
        $want = [...$want, ...array_map(fn (string $one): string => "stops.$one", $some[1])];
    }
    $is("words in $lang", [], array_values(array_unique(array_filter($want, fn (string $key): bool => ! is_string(Illuminate\Support\Arr::get($words, $key))))));
}
// The queue of a panel may take 128 MB, and with many extensions it holds 80 before it begins.
exec(PHP_BINARY.' -d memory_limit=128M '.__DIR__.'/memory.php '.escapeshellarg(dirname((string) (new ReflectionClass(\Valheim\Entries::class))->getFileName())).' 2>&1', $memory, $ended);
$is('a large zip in a queue that is nearly full: '.implode(' ', $memory), 0, $ended);

echo $wrong ? "$asked asked, $wrong wrong\n" : "$asked asked, 0 wrong\n";
exit($wrong ? 1 : 0);
