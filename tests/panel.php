<?php

// The extension on a real panel and node with a pretended game (game.py): tests/run.sh <panel>
declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\Subuser;
use Valheim\Command;
use Valheim\Job;
use Valheim\Jobs;
use Valheim\Look;
use Valheim\Mods;
use Valheim\Past;
use Valheim\Place;
use Valheim\Plan;
use Valheim\Seed;
use Valheim\Seen;
use Valheim\Sheet;
use Valheim\Worlds;

require __DIR__.'/setup.php';
const HOME = '.config/unity3d/IronGate/Valheim';
const LAND = HOME.'/worlds_local';
$text = fn (string $path): string => (string) rescue(fn () => $files->getContent('/'.$path), '', false);
$put = fn (string $path, string $bytes) => $files->putContent('/'.$path, $bytes);
$has = fn (string $path): bool => Place::of($server->fresh())->files->has($path);
$value = fn (string $id): ?string => (new Sheet(Place::of($server->fresh())))->raw($id);
$row = fn (string $id): array => collect($json('rows'))->firstWhere('id', $id) ?? [];
$words = fn (): array => array_column($json('problems') ?? [], 'word');
$booted = fn (): array => (array) json_decode($text('booted.json'), true);
$mark = function () use ($ask, &$full, $json): ?string {
    $ask($full, 'GET', '/settings');

    return $json('mark');
};
$log = fn (string $event): bool => ActivityLog::query()->where('event', "server:valheim.$event")->whereHas('subjects', fn ($some) => $some->where('subject_id', $server->id))->exists();
$fresh = fn () => Cache::forget('valheim:read:'.$server->id);
/** The pretended game writes these lines into its log. */
$say = function (string ...$lines) use ($put, $has, $until, $fresh): void {
    $put('say', implode("\n", $lines));
    $until(fn (): bool => ! $has('say'), 15);
    usleep(400_000);
    $fresh();
};
/** A world as the game keeps it since 1.0, or the pair of before. */
$world = function (string $name, string $what = 'world', bool $pair = false) use ($put): void {
    if ($pair) {
        $put(LAND."/$name.db", $what);
        $put(LAND."/$name.fwl", Seed::file($name, 'OldSeed'));

        return;
    }
    foreach (['fwl2' => 'head', 'db2' => $what, 'chunks' => 'list', 'ok' => 'ok'] as $end => $bytes) {
        $put(LAND."/$name/_main.1.$end", $bytes);
    }
    $put(LAND."/$name/00_00__a_b.chunk", 'chunk');
};
$inside = fn (string $name): string => $text(LAND."/$name/_main.1.db2");
$now = ['restart' => true];
// What the node answers can be bent once: $bend gets every question to it and gives an answer of its own, or null for the real one.
$bend = null;
Http::fake(function ($question) use (&$bend) {
    return $bend === null ? null : $bend($question);
});
$busy = function (string $part, int $times = 1, int $code = 429) use (&$bend): void {
    $bend = function ($question) use (&$bend, $part, &$times, $code) {
        if (! str_contains($question->url(), $part)) {
            return null;
        }
        if (--$times <= 0) {
            $bend = null;
        }

        return Http::response(['error' => 'Too many requests'], $code);
    };
};
try {
    // Who gets in, on every route. A viewer has only "view" and may list files.
    $stamp = '2026-01-01_00-00-00-abcd';
    $plan = ['on' => false, 'copy' => false, 'wait' => 0];
    $person = 'Steam_76561190000000009';
    $routes = [['GET', '/here', [], 200], ['GET', '/overview', [], 200], ['GET', '/now', [], 200], ['GET', '/plan', [], 200], ['GET', '/settings', [], 403], ['GET', '/players', [], 403], ['GET', '/worlds', [], 403], ['GET', '/worlds/link', ['copy' => $stamp], 403],
        ['GET', '/mods', [], 403], ['GET', '/mods/config', ['file' => 'a.cfg'], 403], ['GET', '/store', [], 403], ['GET', '/store/plan', ['owner' => 'a', 'name' => 'b'], 403], ['GET', '/store/news', [], 403],
        ['POST', '/restart', [], 403], ['PUT', '/plan/restart', $plan, 403], ['POST', '/settings', ['values' => ['combat' => 'hard']], 403], ['POST', '/settings/back', ['id' => 1], 403],
        ['POST', '/players', ['list' => 'banned', 'act' => 'add', 'id' => $person], 403], ['POST', '/players', ['list' => 'admin', 'act' => 'add', 'id' => $person], 403], ['POST', '/players/undo', ['list' => 'banned', 'id' => $stamp, 'mark' => 'x'], 403], ['PUT', '/players/keep', ['on' => true], 403], ['POST', '/players/forget', [], 403],
        ['POST', '/worlds/copy', ['of' => 'A'], 403], ['POST', '/worlds/bring', ['from' => 'world', 'id' => 'A', 'as' => 'B'], 403], ['POST', '/worlds/rename', ['of' => 'A', 'as' => 'B'], 403], ['POST', '/worlds/choose', ['name' => 'A'], 403], ['POST', '/worlds/fresh', ['name' => 'A'], 403], ['POST', '/worlds/drop', ['of' => 'A'], 403],
        ['POST', '/worlds/upload', [], 403], ['POST', '/worlds/forget', ['what' => 'copy', 'id' => $stamp], 403],
        ['PUT', '/mods', ['ids' => ['on/A']], 403], ['POST', '/mods/install', ['owner' => 'a', 'name' => 'b'], 403], ['POST', '/mods/upload', [], 403], ['POST', '/mods/take', ['file' => 'a.zip'], 403], ['POST', '/mods/drop', ['id' => 'on/A'], 403], ['POST', '/mods/gone', ['act' => 'clear', 'name' => 'a.zip'], 403],
        ['POST', '/mods/config', ['file' => 'a.cfg', 'mark' => 'x', 'values' => ['1' => 'x']], 403]];
    foreach ($routes as [$method, $path, $body, $want]) {
        $name = "$method $path ".($body['list'] ?? '');
        $is("viewer $name", $want, $ask($viewer, $method, $path, $body));
        $is("stranger $name", 404, $ask($stranger, $method, $path, $body));
        $is("nobody $name", 401, $ask(null, $method, $path, $body));
        if ($want === 403) {
            \Plans\Plans::$open = false;
            $is("closed $name", 403, $ask($full, $method, $path, $body));
            \Plans\Plans::$open = true;
        }
    }
    // Every route of the page is in that list.
    preg_match_all("/Route::(get|post|put)\('([^']+)'/", (string) file_get_contents(__DIR__.'/../routes/server.php'), $all, PREG_SET_ORDER);
    $is('every route was asked', [], array_values(array_diff(array_map(fn (array $one): string => strtoupper($one[1]).' '.$one[2], $all), array_map(fn (array $one): string => "$one[0] $one[1]", $routes))));
    // Each kind of change needs its own right and nothing else opens it.
    $helper = Subuser::query()->where('user_id', $some->id)->where('server_id', $server->id)->first();
    $mine = $helper->permissions;
    foreach (['settings' => '~^/settings~', 'players' => '~^/players~', 'admins' => '~^/players admin$~', 'worlds' => '~^/worlds~', 'mods' => '~^/(mods|store)~', 'restart' => '~^/(restart|plan/restart)$~'] as $right => $paths) {
        $helper->forceFill(['permissions' => array_values(array_diff($mine, ["ext.valheim.$right"]))])->save();
        foreach ($routes as [$method, $path, $body, $want]) {
            $admins = ($body['list'] ?? '') === 'admin';
            if ($want === 403 && preg_match($paths, $path.($admins ? ' admin' : '')) === 1 && ($right !== 'players' || ! $admins)) {
                $is("all but $right: $method $path", 403, $ask($some, $method, $path, $body));
            }
        }
    }
    foreach (['file.delete' => [['POST', '/worlds/drop', ['of' => 'A']], ['POST', '/mods/drop', ['id' => 'on/A']], ['POST', '/worlds/forget', ['what' => 'copy', 'id' => $stamp]]], 'file.update' => [['POST', '/players', ['list' => 'banned', 'act' => 'add', 'id' => $person]], ['PUT', '/mods', ['ids' => ['on/A']]]],
        'file.read-content' => [['GET', '/worlds', []], ['GET', '/mods', []], ['GET', '/mods/config', ['file' => 'a.cfg']]], 'control.stop' => [['POST', '/restart', []], ['PUT', '/plan/restart', $plan]], 'startup.update' => [['POST', '/settings', ['values' => ['combat' => 'hard']]]]] as $right => $some_) {
        $helper->forceFill(['permissions' => array_values(array_diff([...$mine, 'startup.update'], [$right]))])->save();
        foreach ($some_ as [$method, $path, $body]) {
            $is("without $right of the panel: $method $path", 403, $ask($some, $method, $path, $body));
        }
    }
    $helper->forceFill(['permissions' => $mine])->save();

    // Nothing there yet
    $is('first look', [200, 'offline', 'My Server', 'Midgard', null, null], [$ask($full, 'GET', '/overview'), $json('state'), $json('name'), $json('world'), $json('count'), $json('code')]);
    $is('what is said', ['port_next', 'no_world'], $words());
    $is('nothing of the password', false, str_contains((string) $last->getContent(), 'let-me-in'));
    $is('the form', [200, 'My Server', null, true, true, 1800], [$ask($full, 'GET', '/settings'), $row('name')['value'], $row('password')['value'], $row('password')['set'], $row('public')['value'], $row('saveinterval')['value']]);
    $is('no password in the form', false, str_contains((string) $last->getContent(), 'let-me-in'));
    $is('open and shut', [true, false, true, true], [$row('name')['open'], $row('port')['open'], $row('combat')['open'], $row('crossplay')['open']]);
    $is('for whom the start is closed', [200, false, false], [$ask($some, 'GET', '/settings'), $row('name')['open'], $row('combat')['open']]);
    $is('empty lists', [200, [], [], []], [$ask($full, 'GET', '/players'), $json('lists.admin.ids'), $json('lists.banned.ids'), $json('on')]);
    $is('no worlds', [200, []], [$ask($full, 'GET', '/worlds'), $json('worlds')]);
    $is('no mods', [200, [], false, false], [$ask($full, 'GET', '/mods'), $json('mods'), $json('loader.there'), $json('loads')]);
    $is('nothing to restart', [409, 'offline'], [$ask($full, 'POST', '/restart'), $json('stop')]);

    // Changing with the server off
    $save = fn (array $values, array $more = [], $who = null): int => $ask($who ?? $full, 'POST', '/settings', ['values' => $values, 'mark' => $mark()] + $more);
    $line = $server->fresh()->startup;
    $is('save', [200, 'done'], [$save(['name' => 'Ünï (one) #1', 'crossplay' => true, 'public' => false, 'saveinterval' => 900]), $work()?->status]);
    $is('written', ['Ünï (one) #1', '1', '0', '900'], array_map($value, ['name', 'crossplay', 'public', 'saveinterval']));
    $is('only the variables', [$line, true], [$server->fresh()->startup, $log('settings')]);
    $is('rules of the world', [200, 'done'], [$save(['preset' => 'hard', 'combat' => 'veryhard', 'raids' => 'none', 'nomap' => true]), $work()?->status]);
    $ruled = $server->fresh()->startup;
    $is('stand in the command', true, str_contains($ruled, ' -preset hard -modifier combat veryhard -modifier raids none -setkey nomap'));
    $is('and everything else to the letter', $line, str_replace(' -preset hard -modifier combat veryhard -modifier raids none -setkey nomap', '', $ruled));
    $is('one goes', [200, 'done', '', 'hard'], [$save(['raids' => '']), $work()?->status, (string) $value('raids'), $value('preset')]);
    $is('all go', [200, 'done', $line], [$save(['preset' => '', 'combat' => '', 'nomap' => false]), $work()?->status, $server->fresh()->startup]);
    $states = array_map($value, ['name', 'combat', 'crossplay', 'saveinterval', 'password']);
    foreach ([['combat' => 'wild'], ['combat' => 3], ['saveinterval' => 'x'], ['saveinterval' => 1.5], ['saveinterval' => 5], ['backups' => 9999], ['crossplay' => 'yes'], ['name' => "a\nb"], ['name' => "a\u{202e}b"], ['name' => ['a']], ['name' => null], ['name' => ''], ['name' => 'a"b'], ['name' => 'a$(id)'], ['name' => 'a`id`'], ['name' => 'a\\'], ['name' => '{{PASSWORD}}'],
        ['name' => 'a; reboot'], ['name' => '-world'], ['world' => '../../x'], ['world' => 'a/b'], ['world' => 'x" -name "y'], ['password' => 'abcd'], ['password' => 'Midgard'], ['password' => 'x"; id; "'], ['password' => str_repeat('a', 21)], ['port' => 25565], ['savedir' => '/tmp'], ['logfile' => 'x'], ['unheard' => '1'], ['name' => str_repeat('a', 61)]] as $bad) {
        $is('refused '.json_encode($bad), 422, $save($bad));
    }
    $is('nothing of that was written', [$states, $line], [array_map($value, ['name', 'combat', 'crossplay', 'saveinterval', 'password']), $server->fresh()->startup]);
    $is('a name that swallows the password', [422, 'password_inside'], [$save(['name' => 'Come let-me-in now']), $json('stop')]);
    $is('no values', [422, 'value'], [$ask($full, 'POST', '/settings', ['values' => 'x']), $json('stop')]);
    $is('without having looked', [409, 'changed'], [$ask($full, 'POST', '/settings', ['values' => ['combat' => 'hard']]), $json('stop')]);
    $old = $mark();
    ServerVariable::query()->where('server_id', $server->id)->whereRelation('variable', 'env_variable', 'BACKUP_COUNT')->update(['variable_value' => '9']);
    $is('somebody else was faster', [409, 'changed', '900'], [$ask($full, 'POST', '/settings', ['values' => ['saveinterval' => 1200], 'mark' => $old]), $json('stop'), $value('saveinterval')]);
    $is('closed value', 403, $save(['name' => 'Nope'], [], $some));

    // A password leaves no trace
    $is('a password', [200, 'done', 'never-kept'], [$save(['password' => 'never-kept']), $work()?->status, $value('password')]);
    $is('not in any table of ours', false, DB::table('valheim_jobs')->where('data', 'like', '%never-kept%')->exists() || DB::table('valheim_past')->where('data', 'like', '%never-kept%')->exists());
    $is('nor in the log', false, ActivityLog::query()->where('properties', 'like', '%never-kept%')->exists());

    // The way back
    $ask($full, 'GET', '/settings');
    $first = collect($json('before'))->last();
    $is('look at the first', [200, 'My Server', false], [$ask($full, 'POST', '/settings/back', ['id' => $first['id'], 'look' => true]), $json('changes.name'), array_key_exists('password', (array) $json('changes'))]);
    $is('put it back', [200, 'done'], [$ask($full, 'POST', '/settings/back', ['id' => $first['id']]), $work()?->status]);
    $is('it is back, the password stays', ['My Server', '0', '1800', 'never-kept'], array_map($value, ['name', 'crossplay', 'saveinterval', 'password']));
    $is('nothing left of it', [409, 'nothing'], [$ask($full, 'POST', '/settings/back', ['id' => $first['id']]), $json('stop')]);
    $is('no such state', [404, 422], [$ask($full, 'POST', '/settings/back', ['id' => 999999]), $ask($full, 'POST', '/settings/back', ['id' => '../x'])]);
    $other = Past::query()->create(['server_id' => $server->id + 1, 'data' => ['name' => 'Theirs']]);
    $is('not one of another server', 404, $ask($full, 'POST', '/settings/back', ['id' => $other->id]));
    $other->delete();

    // What the owner of the panel wrote out by hand, and an egg with a variable for more
    $fixed = 'python game.py ./valheim_server.x86_64 -name "Fixed name" -port {{SERVER_PORT}} -world "{{WORLD}}" -password "{{PASSWORD}}" -modifier combat easy -modifier luck much -other "a -name b"';
    $server->fresh()->forceFill(['startup' => $fixed])->save();
    $is('fixed by the owner', [200, false, 'easy', true], [$ask($full, 'GET', '/settings'), $row('name')['open'], $row('combat')['value'], $row('combat')['open']]);
    $is('and refused', [403, 'fixed'], [$save(['name' => 'Mine']), $json('stop')]);
    $is('a rule among strangers', [200, 'done', str_replace('-modifier combat easy', '', $fixed)], [$save(['combat' => '']), $work()?->status, str_replace(' -modifier combat easy', '', str_replace('"{{PASSWORD}}" -mod', '"{{PASSWORD}}"  -mod', $server->fresh()->startup))]);
    $extra = Pterodactyl\Models\EggVariable::query()->forceCreate(['egg_id' => $server->egg_id, 'name' => 'More', 'description' => '', 'env_variable' => 'EXTRA_ARGS', 'default_value' => '-other 1', 'user_viewable' => true, 'user_editable' => true, 'rules' => 'nullable|string|max:200']);
    $with = str_replace(' > >(', ' {{EXTRA_ARGS}} > >(', $line);
    $server->fresh()->forceFill(['startup' => $with])->save();
    $is('into the variable for more', [200, 'done', 'hard', $with], [$save(['combat' => 'hard']), $work()?->status, $value('combat'), $server->fresh()->startup]);
    $held = fn (): ?string => ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $extra->id)->value('variable_value');
    $is('beside what was there', [true, true], [str_contains((string) $held(), '-other 1'), str_contains((string) $held(), '-modifier combat hard')]);
    // Rules in two places: each is changed where it stands, and nothing is said twice.
    $server->fresh()->forceFill(['startup' => str_replace('{{EXTRA_ARGS}}', '-modifier raids none {{EXTRA_ARGS}}', $with)])->save();
    $is('rules in two places', [200, 'done', 'muchless', 'easy', 1, 0], [$save(['raids' => 'muchless', 'combat' => 'easy']), $work()?->status, $value('raids'), $value('combat'), substr_count($server->fresh()->startup, '-modifier'), substr_count((string) $held(), 'raids')]);
    // The variable stands behind and says the same rule otherwise: that is what the game takes.
    $server->fresh()->forceFill(['startup' => str_replace('{{EXTRA_ARGS}}', '-modifier combat hard {{EXTRA_ARGS}}', $with)])->save();
    $is('what is said last counts', 'easy', $value('combat'));
    $server->fresh()->forceFill(['startup' => $line])->save();
    ServerVariable::query()->where('variable_id', $extra->id)->delete();
    $extra->delete();
    $server = $server->fresh();
    // Commands of others: a quoted program, a variable used twice, a question for "true", a server nobody can find without a password
    $was = array_map($value, ['name', 'password']);
    $odd = 'echo {{SERVER_NAME}} > told; python game.py "./valheim_server.x86_64" -name "{{SERVER_NAME}}" -port {{SERVER_PORT}} -world "{{WORLD}}" -password "{{PASSWORD}}" -public {{PUBLIC_SERVER}} $( [[ "{{ENABLE_CROSSPLAY}}" == "true" ]] && echo "-crossplay" )';
    $server->fresh()->forceFill(['startup' => $odd])->save();
    $server = $server->fresh();
    foreach (['Two words', 'a (b)', 'x*', '# x', '~'] as $bad) {
        $is("without quotation marks elsewhere: $bad", [422, 'signs'], [$save(['name' => $bad]), $json('stop')]);
    }
    $is('one word is fine', [200, 'done', 'Oneword'], [$save(['name' => 'Oneword']), $work()?->status, $value('name')]);
    $question = Pterodactyl\Models\EggVariable::query()->where('egg_id', $server->egg_id)->where('env_variable', 'ENABLE_CROSSPLAY')->first();
    $question->forceFill(['rules' => 'required|string|in:true,false'])->save();
    $server = $server->fresh();
    $is('crossplay by the word true', [200, 'done', '1', 'true'], [$save(['crossplay' => true, 'combat' => 'hard']), $work()?->status, $value('crossplay'), ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $question->id)->value('variable_value')]);
    $power('start');
    $is('and the game hears it', ['Oneword', true, ['combat' => 'hard']], [$booted()['name'] ?? null, $booted()['crossplay'] ?? null, $booted()['modifiers'] ?? null]);
    $power('stop');
    $question->forceFill(['rules' => 'required|boolean'])->save();
    ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $question->id)->update(['variable_value' => '0']);
    $server->fresh()->forceFill(['startup' => $line])->save();
    $server = $server->fresh();
    ServerVariable::query()->where('server_id', $server->id)->whereRelation('variable', 'env_variable', 'PASSWORD')->update(['variable_value' => '']);
    $is('without a password and in the list', [422, 'password_short'], [$save(['name' => 'Open house', 'public' => true]), $json('stop')]);
    $is('without a password and in no list', [200, 'done'], [$save(['name' => 'Open house', 'public' => false]), $work()?->status]);
    ServerVariable::query()->where('server_id', $server->id)->whereRelation('variable', 'env_variable', 'PASSWORD')->update(['variable_value' => $was[1]]);
    // Everything a name may hold arrives in the game as it was written.
    $strange = "It (is) #1 ~ * [x] ?! %s = a,b";
    $is('a strange name', [200, 'done'], [$save(['name' => $strange]), $work()?->status]);
    $power('start');
    $is('arrives whole', $strange, $booted()['name'] ?? null);
    $power('stop');
    $save(['name' => $was[0]]);
    $work();
    $server->fresh()->forceFill(['startup' => str_replace('$( [[ {{ENABLE_CROSSPLAY}}', '-savedir "/outside" $( [[ {{ENABLE_CROSSPLAY}}', $line)])->save();
    $is('a folder nobody sees', [409, 'outside'], [$ask($full, 'GET', '/worlds'), $json('stop')]);
    $is('is said', true, (function () use ($ask, $full, $words): bool {
        $ask($full, 'GET', '/overview');

        return in_array('outside', $words(), true);
    })());
    $server->fresh()->forceFill(['startup' => $line])->save();
    $server = $server->fresh();

    // The three lists
    $theirs = "// List admin players ID  ONE per line\r\n// a word\r\n76561190000000001\r\nsomething else\r\n";
    $put(HOME.'/adminlist.txt', $theirs);
    $act = fn (string $list, string $act, string $id, array $more = [], $who = null): int => $ask($who ?? $full, 'POST', '/players', ['list' => $list, 'act' => $act, 'id' => $id] + $more);
    $is('an administrator', [200, true], [$act('admin', 'add', $person, ['name' => 'Astrid']), $json('changed')]);
    $is('behind the others', "$theirs$person\r\n", $text(HOME.'/adminlist.txt'));
    $is('twice is once', [200, false], [$act('admin', 'add', '76561190000000009'), $json('changed')]);
    $is('the page shows it', [200, ['76561190000000001', $person], 'Astrid'], [$ask($full, 'GET', '/players'), $json('lists.admin.ids'), collect($json('people'))->firstWhere('id', $person)['name'] ?? null]);
    $before = $json('lists.admin.before.0.id');
    $seen = $json('lists.admin.mark');
    $is('away', [200, true, $theirs], [$act('admin', 'drop', '76561190000000009'), $json('changed'), $text(HOME.'/adminlist.txt')]);
    $is('the page is old', [409, 'changed'], [$ask($full, 'POST', '/players/undo', ['list' => 'admin', 'id' => $before, 'mark' => $seen]), $json('stop')]);
    $ask($full, 'GET', '/players');
    $is('undone', [200, "$theirs$person\r\n"], [$ask($full, 'POST', '/players/undo', ['list' => 'admin', 'id' => $json('lists.admin.before.0.id'), 'mark' => $json('lists.admin.mark')]), $text(HOME.'/adminlist.txt')]);
    $is('no such state of a list', true, in_array($ask($full, 'POST', '/players/undo', ['list' => 'admin', 'id' => '../../x', 'mark' => (function () use ($ask, $full, $json): string {
        $ask($full, 'GET', '/players');

        return $json('lists.admin.mark');
    })()]), [404, 422], true));
    $is('banned', [200, true, true], [$act('banned', 'add', 'Xbox_2535400000000000'), $json('changed'), str_ends_with($text(HOME.'/bannedlist.txt'), "Xbox_2535400000000000\n")]);
    $is('banned by an ID of PlayFab', [200, true, true], [$act('banned', 'add', 'PlayFab_A1B2C3D4E5F60718'), $json('changed'), str_ends_with($text(HOME.'/bannedlist.txt'), "PlayFab_A1B2C3D4E5F60718\n")]);
    $is('and off again', [200, false], [$act('banned', 'drop', 'PlayFab_A1B2C3D4E5F60718'), str_contains($text(HOME.'/bannedlist.txt'), 'PlayFab_')]);
    $is('permitted', [200, true], [$act('permitted', 'add', $person), str_contains($text(HOME.'/permittedlist.txt'), $person)]);
    $ask($full, 'GET', '/overview');
    $is('that shuts out others', true, in_array('only_invited', $words(), true));
    foreach (['', 'abc', "Steam_7656\n1", '../x', 'Steam_1 2', '// x', str_repeat('9', 91)] as $bad) {
        $is('no such person '.json_encode($bad), 422, $act('banned', 'add', $bad));
    }
    $is('no such list', 422, $act('../x', 'add', $person));
    $is('a list of what', 422, $ask($full, 'POST', '/players', ['list' => ['admin'], 'act' => 'add', 'id' => $person]));
    $is('logged', [true, true, true], [$log('admin_add'), $log('banned_add'), $log('admin_back')]);
    $act('permitted', 'drop', $person);
    // Somebody changes the list in the game while it is written here: the file is read again under the lock.
    $put(HOME.'/bannedlist.txt', "76561190000000002\n");
    $act('banned', 'add', $person);
    $is('two at once', "76561190000000002\n$person\n", $text(HOME.'/bannedlist.txt'));
    // The node breaks off in the middle: the list is there afterwards.
    $busy('files/rename', 1, 500);
    $code = $act('banned', 'add', 'Steam_76561190000000003');
    $bend = null;
    $act('banned', 'add', 'Steam_76561190000000004');
    $is('nothing is lost', [true, true, true], [$code >= 400, str_contains($text(HOME.'/bannedlist.txt'), $person), str_contains($text(HOME.'/bannedlist.txt'), 'Steam_76561190000000004')]);

    // Worlds with the server off
    $world('Midgard', 'the first');
    $world('Old land', 'old', true);
    foreach (['X' => 'auto'] as $what) {
        $world('Midgard_backup_auto-20261220-101500', $what);
    }
    $put(LAND.'/Torn.db', 'only one of two');
    $ask($full, 'GET', '/worlds');
    $all = array_column($json('worlds'), null, 'name');
    $is('one without its small file is said to be damaged', [false, true, true], [$all['Torn']['whole'] ?? null, $all['Old land']['whole'] ?? null, $all['Midgard']['whole'] ?? null]);
    Place::of($server)->files->remove(LAND.'/Torn.db');
    $ask($full, 'GET', '/worlds');
    $all = array_column($json('worlds'), null, 'name');
    $is('two worlds', [['Midgard', 'Old land'], true, false, 'folder', 'pair', 'OldSeed'], [array_keys($all), $all['Midgard']['used'] ?? null, $all['Midgard']['open'] ?? null, $all['Midgard']['kind'] ?? null, $all['Old land']['kind'] ?? null, $all['Old land']['seed'] ?? null]);
    $is('and a backup', [['Midgard_backup_auto-20261220-101500'], '2026-12-20T10:15:00', 'number'], [array_column($all['Midgard']['backups'], 'id'), $all['Midgard']['backups'][0]['at'], is_int($all['Midgard']['backups'][0]['size']) ? 'number' : 'none']);
    $is('copy', [200, 'done', null], [$ask($full, 'POST', '/worlds/copy', ['of' => 'Midgard']), ($job = $work())?->status, $job?->note]);
    $is('copy the old', [200, 'done'], [$ask($full, 'POST', '/worlds/copy', ['of' => 'Old land']), $work()?->status]);
    $ask($full, 'GET', '/worlds');
    $copies = collect($json('copies'));
    $copy = $copies->firstWhere('of', 'Midgard')['id'] ?? '';
    $is('they are there', ['hand', true, 2], [$copies->firstWhere('of', 'Midgard')['why'] ?? null, $copies->firstWhere('of', 'Midgard')['packed'] ?? null, $copies->count()]);
    $is('nothing lies about', [], array_values(array_filter(array_keys(Place::of($server)->files->in(LAND)), fn ($name): bool => str_ends_with((string) $name, '.tar.gz'))));
    $is('download', [200, true], [$ask($full, 'GET', '/worlds/link', ['copy' => $copy]), str_contains((string) $json('url'), '/download/file?token=')]);
    $is('no such download', [404, 404], [$ask($full, 'GET', '/worlds/link', ['copy' => '../../x']), $ask($full, 'GET', '/worlds/link', ['copy' => $stamp])]);
    \Plans\Plans::$limits = ['copies' => 2];
    $is('the plan has no more copies', [403, 'most_copies'], [$ask($full, 'POST', '/worlds/copy', ['of' => 'Midgard']), $json('stop')]);
    \Plans\Plans::$limits = [];
    $world('Midgard', 'later');
    $is('not over it unasked', [409, 'there'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Midgard']), $json('stop')]);
    $is('back', [200, 'done', 'the first'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Midgard', 'replace' => true]), $work()?->status, $inside('Midgard')]);
    $ask($full, 'GET', '/worlds');
    $aside = collect($json('copies'))->firstWhere('why', 'back')['id'] ?? '';
    $is('and back again', [200, 'done', 'later'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $aside, 'as' => 'Midgard', 'replace' => true]), $work()?->status, $inside('Midgard')]);
    $is('from the backup of the game', [200, 'done', 'auto', 'auto'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'auto', 'id' => 'Midgard_backup_auto-20261220-101500', 'as' => 'Midgard', 'replace' => true]), $work()?->status, $inside('Midgard'), $inside('Midgard_backup_auto-20261220-101500')]);
    $is('twice under a new name', [200, 'done', 'auto', 'auto'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'world', 'id' => 'Midgard', 'as' => 'Second']), $work()?->status, $inside('Second'), $inside('Midgard')]);
    $is('the old one twice', [200, 'done', 'old', true], [$ask($full, 'POST', '/worlds/bring', ['from' => 'world', 'id' => 'Old land', 'as' => 'Old two']), $work()?->status, $text(LAND.'/Old two.db'), $has(LAND.'/Old two.fwl')]);
    // A copy that was cut: the world of now stays
    $note = json_decode($text(Worlds::COPIES."/$copy/note.json"), true);
    $put(Worlds::COPIES."/$copy/note.json", json_encode(['files' => ['more.bin' => 5] + $note['files']] + $note));
    $is('a broken copy', [200, 'failed', 'copy_broken', 'auto'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Midgard', 'replace' => true]), ($job = $work())?->status, $job?->note, $inside('Midgard')]);
    $put(Worlds::COPIES."/$copy/note.json", json_encode($note));
    foreach ([429, 500] as $code) {
        $busy($code === 429 ? 'files/decompress' : 'files/list-directory', 1, $code);
        $is("a node that says $code", [200, 'done', 'the first'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Midgard', 'replace' => true]) === 200 ? 200 : $ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Midgard', 'replace' => true]), $work()?->status, $inside('Midgard')]);
        $bend = null;
    }
    // The node breaks off after the old world went aside, and the way back too: nothing is lost, and it is mended before anything else happens.
    $world('Midgard', 'precious');
    $renames = 0;
    $is('begun', 200, $ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Midgard', 'replace' => true]));
    $bend = function ($question) use (&$renames, &$gone) {
        if (! str_contains($question->url(), 'files/rename')) {
            return null;
        }
        $body = json_encode($question->data()) ?: '';
        // From the moment the old one is aside, no move works any more.
        if ($renames > 0 || str_contains($body, 'unpacked')) {
            $renames++;

            return Http::response(['error' => 'broken'], 400);
        }

        return null;
    };
    // A node that is away is asked again for half an hour; here that time is over.
    $work(3);
    $job = Job::query()->where('server_id', $server->id)->where('status', 'running')->first();
    $is('still trying', true, isset($job?->data['away']));
    $job?->forceFill(['data' => ['away' => time() - 3600] + $job->data])->save();
    $job = $work();
    $is('half done', ['failed', 'half', false], [$job?->status, $job?->note, $has(LAND.'/Midgard')]);
    $is('nothing else may happen', [502, 'half'], [$ask($full, 'POST', '/worlds/copy', ['of' => 'Second']), $json('stop')]);
    $bend = null;
    $is('mended by itself', [200, 'precious'], [$ask($full, 'POST', '/worlds/copy', ['of' => 'Second']), $inside('Midgard')]);
    $work();
    $is('and said', 'node', Job::query()->find($job->id)->note);
    $is('rename', [200, 'done', 'auto', false], [$ask($full, 'POST', '/worlds/rename', ['of' => 'Second', 'as' => 'Third']), $work()?->status, $inside('Third'), $has(LAND.'/Second')]);
    $is('rename the pair', [200, 'done', true, true], [$ask($full, 'POST', '/worlds/rename', ['of' => 'Old two', 'as' => 'Old three']), $work()?->status, $has(LAND.'/Old three.db'), $has(LAND.'/Old three.fwl')]);
    $is('rename onto another', [409, 'there'], [$ask($full, 'POST', '/worlds/rename', ['of' => 'Third', 'as' => 'Midgard']), $json('stop')]);
    $is('rename the used one', [200, 'done', 'Asgard', 'precious'], [$ask($full, 'POST', '/worlds/rename', ['of' => 'Midgard', 'as' => 'Asgard']), $work()?->status, $value('world'), $inside('Asgard')]);
    $is('without the right for the start', 403, $ask($some, 'POST', '/worlds/rename', ['of' => 'Asgard', 'as' => 'Midgard']));
    $is('choose', [200, 'done', 'Old land'], [$ask($full, 'POST', '/worlds/choose', ['name' => 'Old land']), $work()?->status, $value('world')]);
    $is('the same again', [409, 'used'], [$ask($full, 'POST', '/worlds/choose', ['name' => 'Old land']), $json('stop')]);
    $is('fresh with a seed', [200, 'done', 'New land', ['name' => 'New land', 'seed' => 'Abc123']], [$ask($full, 'POST', '/worlds/fresh', ['name' => 'New land', 'seed' => 'Abc123']), $work()?->status, $value('world'), Seed::read($text(LAND.'/New land.fwl'))]);
    $is('not over one that is there', [409, 'there'], [$ask($full, 'POST', '/worlds/fresh', ['name' => 'asgard']), $json('stop')]);
    foreach ([['name' => '../x'], ['name' => ''], ['name' => 'a"b'], ['name' => 'a$(id)'], ['name' => 'Fine', 'seed' => 'a b'], ['name' => 'Fine', 'seed' => str_repeat('a', 11)], ['name' => str_repeat('a', 30)]] as $bad) {
        $is('no such new world '.json_encode($bad), 422, $ask($full, 'POST', '/worlds/fresh', $bad));
    }
    $is('delete', [200, 'done', false], [$ask($full, 'POST', '/worlds/drop', ['of' => 'Third']), $work()?->status, $has(LAND.'/Third')]);
    $ask($full, 'GET', '/worlds');
    $gone = collect($json('copies'))->firstWhere('why', 'gone')['id'] ?? '';
    $is('and back', [200, 'done', 'auto'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $gone, 'as' => 'Third']), $work()?->status, $inside('Third')]);
    foreach (['../x', '..', 'a/b', 'Unheard'] as $bad) {
        $is("no such world: $bad", [404, 404, 404, 404], [$ask($full, 'POST', '/worlds/copy', ['of' => $bad]), $ask($full, 'POST', '/worlds/drop', ['of' => $bad]), $ask($full, 'POST', '/worlds/rename', ['of' => $bad, 'as' => 'Fine']), $ask($full, 'POST', '/worlds/choose', ['name' => $bad])]);
        $is("nor as a target: $bad", true, in_array($ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => $bad]), $bad === 'Unheard' ? [200] : [422], true));
        $work();
    }
    foreach (['..', '../../etc', "$copy/../x"] as $bad) {
        $is("no such copy: $bad", [true, true], [in_array($ask($full, 'POST', '/worlds/forget', ['what' => 'copy', 'id' => $bad]), [404, 422], true), in_array($ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $bad, 'as' => 'Fine']), [404, 422], true)]);
    }
    $is('a copy for good', [200, false], [$ask($full, 'POST', '/worlds/forget', ['what' => 'copy', 'id' => $aside]), $has(Worlds::COPIES."/$aside")]);

    // Worlds that arrive
    $is('a way in', [200, true, Worlds::ARRIVALS], [$ask($full, 'POST', '/worlds/upload'), str_contains((string) $json('url'), '/upload/file?token='), $json('folder')]);
    $take = function (string $name, string $bytes, string $as = 'Arrived') use ($put, $ask, $full, $json, $work): string {
        $put(Worlds::ARRIVALS."/$name", $bytes);
        $code = $ask($full, 'POST', '/worlds/bring', ['from' => 'file', 'id' => $name, 'as' => $as]);
        $job = $code === 200 ? $work() : null;

        return $job === null ? "$code ".$json('stop') : trim("$job->status $job->note");
    };
    $small = ['_main.3.fwl2' => 'a', '_main.3.db2' => 'came', '_main.3.ok' => '', '00_00__a_b.chunk' => 'c'];
    $deep = fn (string $in): array => array_combine(array_map(fn (string $file): string => "$in/$file", array_keys($small)), $small);
    $is('a folder in a zip', ['done', 'came'], [$take('one.zip', archive($deep('worlds_local/Far') + ['__MACOSX/worlds_local/Far/._x' => 'x'])), $text(LAND.'/Arrived/_main.3.db2')]);
    $is('its zip is gone', false, $has(Worlds::ARRIVALS.'/one.zip'));
    // A job takes a world away while the page is reading: listed just now, gone when it is opened.
    $put(LAND.'/Passing/_main.1.db2', 'x');
    $race = Place::of($server->fresh());
    $race->files->in(LAND);
    $other = Place::of($server->fresh());
    $other->files->in(LAND);
    $files->deleteFiles('/'.LAND, ['Passing']);
    $is('a folder gone meanwhile is empty, no error', [], $race->files->in(LAND.'/Passing'));
    $is('a world gone meanwhile is not in the list', [false, true], (function () use ($other): array {
        $names = array_column((new Worlds($other, new Sheet($other)))->all([]), 'name');

        return [in_array('Passing', $names, true), in_array('Arrived', $names, true)];
    })());
    $is('files without a folder', 'done', $take('flat.zip', archive($small), 'Flat'));
    $is('a pair in a zip', ['done', 'pair'], [$take('pair.zip', archive(['Far.db' => 'pair', 'Far.fwl' => Seed::file('Far', 'abc'), 'Far_backup_20260128101500.db' => 'x', 'Far_backup_20260128101500.fwl' => Seed::file('Far', 'abc')]), 'Came'), $text(LAND.'/Came.db')]);
    $put(Worlds::ARRIVALS.'/Loose.db', 'loose');
    $put(Worlds::ARRIVALS.'/Loose.fwl', Seed::file('Loose', 'abc'));
    $put(Worlds::ARRIVALS.'/Alone.db', 'alone');
    $ask($full, 'GET', '/worlds');
    $is('what lies there', ['Alone.db' => 'half', 'Loose' => 'pair'], (function (array $all): array {
        ksort($all);

        return $all;
    })(array_column($json('arrivals'), 'kind', 'name')));
    $is('a loose pair', [200, 'done', 'loose', false], [$ask($full, 'POST', '/worlds/bring', ['from' => 'file', 'id' => 'Loose', 'as' => 'Loose']), $work()?->status, $text(LAND.'/Loose.db'), $has(Worlds::ARRIVALS.'/Loose.db')]);
    $is('put away', [200, false], [$ask($full, 'POST', '/worlds/forget', ['what' => 'file', 'id' => 'Alone.db']), $has(Worlds::ARRIVALS.'/Alone.db')]);
    $link = fn (int $kind) => fn (ZipArchive $zip) => $zip->addFromString('Evil/link', '/etc/passwd') && $zip->setExternalAttributesName('Evil/link', $kind, 0120777 << 16);
    $good = $deep('Evil');
    $wicked = ['out.zip' => archive(['../../evil.txt' => 'x'] + $good), 'root.zip' => archive(['/evil.txt' => 'x'] + $good), 'win.zip' => archive(['..\\evil.txt' => 'x'] + $good), 'link.zip' => archive($good, $link(ZipArchive::OPSYS_UNIX)), 'mac.zip' => archive($good, $link(19)),
        'cut.zip' => substr(archive($good), 0, 200), 'none.zip' => 'not a zip', 'bomb.zip' => archive($good + array_combine(array_map(fn (int $n): string => "Evil/$n", range(1, 10)), array_fill(0, 10, str_repeat("\0", 60_000_000))))];
    foreach ($wicked as $name => $bytes) {
        $is("wicked $name", 'failed archive', $take($name, $bytes, 'Evil'));
        $is("$name left nothing", [false, false, false], [$has('evil.txt'), $has(LAND.'/Evil'), $has(LAND.'/evil.txt')]);
        $ask($full, 'POST', '/worlds/forget', ['what' => 'file', 'id' => $name]);
    }
    $is('no world inside', 'failed no_world_in', $take('empty.zip', archive(['a.txt' => 'x']), 'Evil'));
    $is('two worlds inside', 'failed many_worlds', $take('two.zip', archive($deep('A') + $deep('B')), 'Evil'));
    $is('half a pair inside', 'failed half_pair', $take('half.zip', archive(['A.fwl' => 'x']), 'Evil'));
    foreach (['../../game.py', '..zip', 'a.tar', 'Unheard.zip', '.valheim/x.zip'] as $bad) {
        $is("no such upload: $bad", [404, 404], [$ask($full, 'POST', '/worlds/bring', ['from' => 'file', 'id' => $bad, 'as' => 'Fine']), $ask($full, 'POST', '/worlds/forget', ['what' => 'file', 'id' => $bad])]);
    }
    foreach (['Flat', 'Came', 'Loose', 'Arrived', 'Unheard'] as $name) {
        $ask($full, 'POST', '/worlds/drop', ['of' => $name]);
        $work();
    }

    // The game runs
    $ask($full, 'POST', '/worlds/choose', ['name' => 'Asgard']);
    $work();
    $save(['crossplay' => true, 'password' => 'let-me-in', 'combat' => 'hard']);
    $work();
    sleep(1);
    $power('start');
    $is('started as told', ['My Server', 'Asgard', true, ['combat' => 'hard'], 9], [$booted()['name'] ?? null, $booted()['world'] ?? null, $booted()['crossplay'] ?? null, $booted()['modifiers'] ?? null, $booted()['length'] ?? null]);
    $fresh();
    $is('the overview', [200, 'running', '1.0.12', '123456', 0, 'Asgard', true], [$ask($full, 'GET', '/overview'), $json('state'), $json('version'), $json('code'), $json('count'), $json('world'), $json('ready')]);
    $say('12/28/2026 10:00:00: PlayFab socket with remote ID playfab/A1B2C3D4E5F60718 received local Platform ID Steam_76561190000000021', '12/28/2026 10:00:01: Player joined server "My Server" that has join code 123456, now 1 player(s)', '12/28/2026 10:00:02: Got character ZDOID from Freya : 12345:1', '12/28/2026 10:00:03: Time 25200.5, day:14    nextm:27000  skipspeed:150',
        '12/28/2026 10:00:04: Peer playfab/00FF00FF00FF00FF has wrong password');
    $is('somebody is on', [200, 1, ['Freya'], 14], [$ask($full, 'GET', '/overview'), $json('count'), $json('names'), $json('day')]);
    $is('names only for whom they are', [200, []], [$ask($viewer, 'GET', '/overview'), $json('names')]);
    $is('who it is', [200, 'Steam_76561190000000021', 'password'], [$ask($full, 'GET', '/players'), $json('on.0.id'), $json('refused.0.why')]);
    $is('read again it is the same', [200, 1, 1], [(function () use ($fresh, $ask, $full): int {
        $fresh();

        return $ask($full, 'GET', '/players');
    })(), count($json('on')), count($json('refused'))]);
    sleep(6); // What was written in the first seconds of a start still counted for it.
    $is('no restart unasked', [409, 'restart_needed'], [$save(['combat' => 'easy']), $json('stop')]);
    $is('for the next start', [200, null, 'easy', true], [$save(['combat' => 'easy'], ['later' => true]), $json('job'), $value('combat'), $log('settings_later')]);
    $ask($full, 'GET', '/overview');
    $is('that waits', true, in_array('waiting', $words(), true));
    // Two people save in the same moment, both from the same page: nothing the first one wrote may be lost.
    $old = $mark();
    $first = true;
    $bend = function ($question) use (&$bend, &$first, $server): null {
        if ($first && str_contains($question->url(), $server->uuid)) {
            $first = false;
            $bend = null;
            ServerVariable::query()->where('server_id', $server->id)->whereRelation('variable', 'env_variable', 'SERVER_NAME')->update(['variable_value' => 'Of the other']);
        }

        return null;
    };
    $is('two at once while it runs', [409, 'changed', 'Of the other', 'easy'], [$ask($full, 'POST', '/settings', ['values' => ['name' => 'Mine', 'combat' => 'hard'], 'mark' => $old, 'later' => true]), $json('stop'), $value('name'), $value('combat')]);
    $bend = null;
    $is('two at once with a restart', [200, 'failed', 'changed', 'Third'], (function () use ($save, $server, $work, $value): array {
        $code = $save(['name' => 'Mine'], ['restart' => true]);
        ServerVariable::query()->where('server_id', $server->id)->whereRelation('variable', 'env_variable', 'SERVER_NAME')->update(['variable_value' => 'Third']);
        $job = $work();

        return [$code, $job?->status, $job?->note, $value('name')];
    })());
    $is('it runs again', 'running', $until(fn (): bool => $state() === 'running', 30) ? 'running' : $state());
    $is('with a restart', [200, 'done', 'My Server', 'running'], [$save(['name' => 'My Server'], $now), $work()?->status, $booted()['name'] ?? null, $state()]);
    $fresh();
    $is('nobody is on after that', [200, [], 1], [$ask($full, 'GET', '/players'), $json('on'), collect($json('people'))->where('name', 'Freya')->count()]);

    // Nothing touches the world the game has open
    $is('not deleted', [409, 'open'], [$ask($full, 'POST', '/worlds/drop', ['of' => 'Asgard']), $json('stop')]);
    $is('not replaced unasked', [409, 'restart_needed'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Asgard', 'replace' => true]), $json('stop')]);
    $is('not renamed unasked', [409, 'restart_needed'], [$ask($full, 'POST', '/worlds/rename', ['of' => 'Asgard', 'as' => 'Vanaheim']), $json('stop')]);
    $is('another one may go', [200, 'done', 'running'], [$ask($full, 'POST', '/worlds/drop', ['of' => 'Third']), $work()?->status, $state()]);
    $is('choose for later: the open one stays open', [200, null], [$save(['world' => 'Old land'], ['later' => true]), $json('job')]);
    $fresh();
    $is('still not deleted', [409, 'open'], [$ask($full, 'POST', '/worlds/drop', ['of' => 'Asgard']), $json('stop')]);
    $ask($full, 'GET', '/overview');
    $is('and it is said', true, in_array('other_world', $words(), true));
    $save(['world' => 'Asgard'], ['later' => true]);
    $is('a copy while it runs', [200, 'done', 'running'], [$ask($full, 'POST', '/worlds/copy', ['of' => 'Asgard', 'later' => true]), $work()?->status, $state()]);
    $is('a copy with a restart', [200, 'done', 'running'], [$ask($full, 'POST', '/worlds/copy', ['of' => 'Asgard'] + $now), $work()?->status, $state()]);
    $is('back while it runs', [200, 'done', 'running'], [$ask($full, 'POST', '/worlds/bring', ['from' => 'copy', 'id' => $copy, 'as' => 'Asgard', 'replace' => true] + $now), $work()?->status, $state()]);
    $is('rename while it runs', [200, 'done', 'Vanaheim', 'Vanaheim'], [$ask($full, 'POST', '/worlds/rename', ['of' => 'Asgard', 'as' => 'Vanaheim'] + $now), $work()?->status, $value('world'), $booted()['world'] ?? null]);
    $is('restart with a copy', [200, 'done', 'running'], [$ask($full, 'POST', '/restart', ['copy' => true]  + $now), $work()?->status, $state()]);
    $is('one thing at a time', [200, 409, 'working', 409], [$ask($full, 'POST', '/restart', $now), $ask($full, 'POST', '/worlds/copy', ['of' => 'Old land']), $json('stop'), $ask($full, 'POST', '/players', ['list' => 'banned', 'act' => 'add', 'id' => $person])]);
    $is('and then done', 'done', $work()?->status);
    // Whoever asked for it loses the right before it happens
    $ask($full, 'POST', '/settings', ['values' => ['combat' => 'veryhard'], 'mark' => $mark()] + $now);
    $boss = Subuser::query()->where('user_id', $full->id)->where('server_id', $server->id)->first();
    $rights = $boss->permissions;
    $boss->forceFill(['permissions' => ['websocket.connect']])->save();
    $job = $work();
    $boss->forceFill(['permissions' => $rights])->save();
    $is('a right that is gone', ['failed', 'rights', 'easy'], [$job?->status, $job?->note, $value('combat')]);

    // Mods
    $until(fn (): bool => $state() === 'running', 30);
    $power('stop');
    $lay = function (string $name, string $bytes, array $more = []) use ($put, $ask, $full, $json, $work): string {
        $put(Mods::ARRIVALS."/$name", $bytes);
        $code = $ask($full, 'POST', '/mods/take', ['file' => $name] + $more);
        $job = $code === 200 ? $work() : null;

        return $job === null ? "$code ".$json('stop') : trim("$job->status $job->note");
    };
    $is('a way in for mods', [200, Mods::ARRIVALS], [$ask($full, 'POST', '/mods/upload'), $json('folder')]);
    $is('the loader', ['done', 'core 5.4.2333', true, true], [$lay('denikson-BepInExPack_Valheim-5.4.2333.zip', loader()), $text('BepInEx/core/BepInEx.dll'), $has('winhttp.dll'), $has('BepInEx/config/BepInEx.cfg')]);
    $ask($full, 'GET', '/overview');
    $is('that nothing loads it is said', true, in_array('loader_off', $words(), true));
    $put('BepInEx/config/BepInEx.cfg', 'mine');
    $is('there already', '409 there', $lay('denikson-BepInExPack_Valheim-5.4.2400.zip', loader('5.4.2400')));
    $is('a newer loader', ['done', 'core 5.4.2400', 'mine'], [$lay('denikson-BepInExPack_Valheim-5.4.2400.zip', loader('5.4.2400'), ['replace' => true]), $text('BepInEx/core/BepInEx.dll'), $text('BepInEx/config/BepInEx.cfg')]);
    $alpha = fn (string $version): string => archive(['manifest.json' => manifest('Alpha', $version, ['denikson-BepInExPack_Valheim-5.4.2333', 'Maker-Beta-1.0.0', 'nonsense']), 'Alpha.dll' => "alpha $version", 'icon.png' => 'x', 'config/made.up.alpha.cfg' => CFG, 'patchers/Early.dll' => 'early']);
    $is('a mod', ['done', 'alpha 1.0.0', 'early', CFG], [$lay('Maker-Alpha-1.0.0.zip', $alpha('1.0.0')), $text('BepInEx/plugins/Maker-Alpha/Alpha.dll'), $text('BepInEx/patchers/Maker-Alpha/Early.dll'), $text('BepInEx/config/made.up.alpha.cfg')]);
    $is('in more folders', ['done', true, true], [$lay('Maker-Beta-1.0.0.zip', archive(['Beta/BepInEx/plugins/Beta.dll' => 'beta', 'Beta/BepInEx/plugins/lang/en.json' => '{}', 'Beta/manifest.json' => manifest('Beta', '1.0.0')])), $has('BepInEx/plugins/Maker-Beta/Beta.dll'), $has('BepInEx/plugins/Maker-Beta/lang/en.json')]);
    $is('a mod cannot change the loader', ['done', 'core 5.4.2400'], [$lay('Maker-Wild-1.0.0.zip', archive(['manifest.json' => manifest('Wild', '1.0.0'), 'BepInEx/core/BepInEx.dll' => 'wild', 'BepInEx/plugins/W.dll' => 'w'])), $text('BepInEx/core/BepInEx.dll')]);
    $is('the list', [200, ['Alpha' => '1.0.0', 'Beta' => '1.0.0', 'Wild' => '1.0.0'], '5.4.2400'], [$ask($full, 'GET', '/mods'), array_column($json('mods'), 'version', 'name'), $json('loader.version')]);
    $is('what it needs', ['denikson-BepInExPack_Valheim-5.4.2333', 'Maker-Beta-1.0.0'], collect($json('mods'))->firstWhere('name', 'Alpha')['needs'] ?? null);
    $is('there already as well', '409 there', $lay('Maker-Alpha-1.1.0.zip', $alpha('1.1.0')));
    $is('newer', ['done', 'alpha 1.1.0'], [$lay('Maker-Alpha-1.1.0.zip', $alpha('1.1.0'), ['replace' => true]), $text('BepInEx/plugins/Maker-Alpha/Alpha.dll')]);
    foreach ($wicked as $name => $bytes) {
        $is("wicked mod $name", 'failed archive', $lay($name, $bytes));
        $is("$name left nothing", [false, false], [$has('evil.txt'), $has('BepInEx/plugins/'.substr($name, 0, -4))]);
        $is("$name put away", 200, $ask($full, 'POST', '/mods/gone', ['act' => 'clear', 'name' => $name]));
    }
    $is('no mod inside', 'failed no_mod', $lay('nothing.zip', archive(['a.txt' => 'x'])));
    foreach (['../../game.py', 'a.tar', '..zip', '.valheim/x.zip'] as $bad) {
        $is("no archive: $bad", [404, 404], [$ask($full, 'POST', '/mods/take', ['file' => $bad]), $ask($full, 'POST', '/mods/gone', ['act' => 'clear', 'name' => $bad])]);
    }
    $is('off', [200, 'done', true, true, false, false], [$ask($full, 'PUT', '/mods', ['ids' => ['on/Maker-Alpha']]), $work()?->status, $has(Mods::OFF.'/plugins/Maker-Alpha/Alpha.dll'), $has(Mods::OFF.'/patchers/Maker-Alpha/Early.dll'), $has('BepInEx/plugins/Maker-Alpha'), $has('BepInEx/patchers/Maker-Alpha')]);
    $is('newer while off stays off', ['done', true, false], [$lay('Maker-Alpha-1.2.0.zip', $alpha('1.2.0'), ['replace' => true]), $has(Mods::OFF.'/plugins/Maker-Alpha/Alpha.dll'), $has('BepInEx/plugins/Maker-Alpha')]);
    \Plans\Plans::$limits = ['mods' => false];
    $is('the plan has no mods', [403, 'plan', 403, 403, 403], [$ask($full, 'PUT', '/mods', ['ids' => ['off/Maker-Alpha']]), $json('stop'), $ask($full, 'POST', '/mods/upload'), $ask($full, 'POST', '/mods/take', ['file' => 'nothing.zip']), $ask($full, 'POST', '/mods/install', ['owner' => 'a', 'name' => 'b'])]);
    $is('but off and away', [200, 'done'], [$ask($full, 'POST', '/mods/drop', ['id' => 'on/Maker-Wild']), $work()?->status]);
    \Plans\Plans::$limits = [];
    $ask($full, 'GET', '/mods');
    $gone = collect($json('gone'))->firstWhere('name', 'Maker-Wild') ?? ['id' => '', 'name' => ''];
    $is('bring it back', [200, 'done', true], [$ask($full, 'POST', '/mods/gone', ['act' => 'back', 'id' => $gone['id'], 'name' => $gone['name']]), $work()?->status, $has(Mods::OFF.'/plugins/Maker-Wild')]);
    $ask($full, 'POST', '/mods/drop', ['id' => 'off/Maker-Wild']);
    $work();
    $ask($full, 'GET', '/mods');
    $gone = collect($json('gone'))->firstWhere('name', 'Maker-Wild') ?? ['id' => '', 'name' => ''];
    $is('for good', [200, false, 404], [$ask($full, 'POST', '/mods/gone', ['act' => 'forget', 'id' => $gone['id'], 'name' => $gone['name']]), $has(Mods::GONE."/{$gone['id']}"), $ask($full, 'POST', '/mods/gone', ['act' => 'forget', 'id' => $gone['id'], 'name' => $gone['name']])]);
    foreach (['on/..', '../x', 'on/a/b', 'x/A', 'on/Unheard'] as $bad) {
        $is("no such mod: $bad", [404, 404], [$ask($full, 'PUT', '/mods', ['ids' => [$bad]]), $ask($full, 'POST', '/mods/drop', ['id' => $bad])]);
    }

    // The settings of a mod
    $cfg = 'made.up.alpha.cfg';
    $read = fn (): int => $ask($full, 'GET', '/mods/config', ['file' => $cfg]);
    $is('its form', [200, 6, false], [$read(), count($json('rows')), str_contains((string) $last->getContent(), 'hidden')]);
    $at = array_column($json('rows'), 'id', 'key');
    $old = $json('mark');
    $is('written', [200, str_replace('Factor = 2', 'Factor = 4', CFG)], [$ask($full, 'POST', '/mods/config', ['file' => $cfg, 'mark' => $old, 'values' => [$at['Factor'] => '4']]), $text("BepInEx/config/$cfg")]);
    $is('the page is old here too', [409, 'changed'], [$ask($full, 'POST', '/mods/config', ['file' => $cfg, 'mark' => $old, 'values' => [$at['Factor'] => '5']]), $json('stop')]);
    $read();
    foreach ([[$at['Factor'] => '99'], [$at['Enabled'] => 'maybe'], [$at['Some'] => "a\nb"], ['x' => '1'], 'x', []] as $bad) {
        $is('not written '.json_encode($bad), 422, $ask($full, 'POST', '/mods/config', ['file' => $cfg, 'mark' => $json('mark') ?? md5($text("BepInEx/config/$cfg")), 'values' => $bad]));
    }
    $read();
    $is('and back', [200, CFG], [$ask($full, 'POST', '/mods/config', ['file' => $cfg, 'mark' => $json('mark'), 'back' => $json('before.0.id')]), $text("BepInEx/config/$cfg")]);
    foreach (['../../game.py', '../x.cfg', 'a.txt', '/etc/x.cfg', 'unheard.cfg'] as $bad) {
        $is("no such settings: $bad", [404, 404], [$ask($full, 'GET', '/mods/config', ['file' => $bad]), $ask($full, 'POST', '/mods/config', ['file' => $bad, 'mark' => 'x', 'values' => ['1' => 'x']])]);
    }

    // Thunderstore, with answers of our own. The node fetches; here we lay the file down for it.
    $shop = function (array $more = []) use (&$bend, $put, $alpha): void {
        $zips = ['Maker-Gamma-2.0.0' => archive(['manifest.json' => manifest('Gamma', '2.0.0', ['Maker-Beta-1.1.0']), 'Gamma.dll' => 'gamma']), 'Maker-Beta-1.1.0' => archive(['manifest.json' => manifest('Beta', '1.1.0'), 'Beta.dll' => 'beta 1.1.0'])];
        $about = fn (string $name, string $version, array $needs): array => ['is_deprecated' => $name === 'Gamma', 'latest' => ['version_number' => $version, 'dependencies' => $needs, 'description' => "About $name <script>"], 'community_listings' => [['community' => 'valheim', 'categories' => ['Mods', 'Server-side']]]];
        $bend = function ($question) use ($more, $zips, $about, $put) {
            $url = $question->url();
            foreach ($more as $part => $answer) {
                if (str_contains($url, $part)) {
                    return is_callable($answer) ? $answer($question) : $answer;
                }
            }
            if (str_contains($url, 'files/pull') && $question->method() === 'POST') {
                $data = $question->data();
                $put(Mods::ARRIVALS.'/'.($data['file_name'] ?? $data['filename']), $zips[substr($data['file_name'] ?? $data['filename'], 0, -4)]);

                return Http::response(['identifier' => 'done']);
            }
            if (! str_contains($url, 'thunderstore.io')) {
                return null;
            }

            return match (true) {
                str_contains($url, '/listing/valheim/') => Http::response(['count' => 41, 'next' => 'more', 'results' => [['namespace' => 'Maker', 'name' => 'Gamma', 'description' => 'What it does', 'download_count' => 5, 'last_updated' => '2026-12-01T00:00:00Z', 'size' => 10, 'categories' => [['name' => 'Server-side']], 'is_deprecated' => true], ['namespace' => '../x', 'name' => 'Bad']]]),
                str_contains($url, '/Gamma/versions/') => Http::response([['version_number' => '1.0.0', 'datetime_created' => 'x'], ['version_number' => '2.0.0', 'datetime_created' => 'x'], ['version_number' => 'x']]),
                str_contains($url, '/package/download/') => Http::response('', 302, ['Location' => 'https://gcdn.thunderstore.io/live/'.basename(dirname($url, 2)).'/'.explode('/', $url)[5].'-'.explode('/', $url)[6].'-'.explode('/', $url)[7].'.zip']),
                str_contains($url, 'gcdn.thunderstore.io') => Http::response('', 200, ['Content-Length' => (string) strlen($zips[basename($url, '.zip')])]),
                str_contains($url, '/package/Maker/Gamma/') => Http::response($about('Gamma', '2.0.0', ['Maker-Beta-1.0.0', 'denikson-BepInExPack_Valheim-5.4.2333', '../../x'])),
                str_contains($url, '/package/Maker/Beta/') => Http::response($about('Beta', '1.1.0', ['Maker-Gamma-2.0.0'])),
                str_contains($url, '/package/Maker/Alpha/') => Http::response($about('Alpha', '9.0.0', [])),
                str_contains($url, '/package/denikson/') => Http::response($about('BepInExPack_Valheim', '5.4.2400', [])),
                default => Http::response(['detail' => 'Not found.'], 404),
            };
        };
    };
    $bare = function () use (&$bend): void {
        $bend = null;
        foreach (['/api/experimental/package/Maker/Gamma/', '/api/experimental/package/Maker/Beta/', '/api/experimental/package/Maker/Alpha/', '/api/experimental/package/Maker/Unheard/', '/api/experimental/package/denikson/BepInExPack_Valheim/', '/api/cyberstorm/package/Maker/Gamma/versions/'] as $path) {
            Cache::forget('valheim:store:'.md5($path));
        }
    };
    $bare();
    $shop();
    $word = 'made-up-'.bin2hex(random_bytes(4));
    $is('search', [200, ['Gamma'], 'server', true], [$ask($full, 'GET', '/store', ['words' => $word]), array_column($json('results') ?? [], 'name'), $json('results.0.sides'), $json('results.0.old')]);
    $is('odd searches', [422, 422, 422], [$ask($full, 'GET', '/store', ['page' => 0]), $ask($full, 'GET', '/store', ['order' => 'x']), $ask($full, 'GET', '/store', ['words' => str_repeat('a', 81)])]);
    $is('what comes with it', [200, ['Maker-Beta update', 'denikson-BepInExPack_Valheim stays', 'Maker-Gamma new'], ['2.0.0', '1.0.0']], [$ask($full, 'GET', '/store/plan', ['owner' => 'Maker', 'name' => 'Gamma']), array_map(fn (array $one): string => "{$one['owner']}-{$one['name']} {$one['act']}", $json('items') ?? []), array_column($json('versions') ?? [], 'version')]);
    $is('no such mod there', [404, 'store_gone'], [$ask($full, 'GET', '/store/plan', ['owner' => 'Maker', 'name' => 'Unheard']), $json('stop')]);
    $is('odd names', [422, 422], [$ask($full, 'GET', '/store/plan', ['owner' => '../x', 'name' => 'b']), $ask($full, 'POST', '/mods/install', ['owner' => 'Maker', 'name' => 'Gamma', 'version' => '../1'])]);
    $is('install', [200, 'done', null, 'gamma', 'beta 1.1.0'], [$ask($full, 'POST', '/mods/install', ['owner' => 'Maker', 'name' => 'Gamma']), ($job = $work())?->status, $job?->note, $text('BepInEx/plugins/Maker-Gamma/Gamma.dll'), $text('BepInEx/plugins/Maker-Beta/Beta.dll')]);
    $is('who needs it', [200, 'server'], [$ask($full, 'GET', '/mods'), collect($json('mods'))->firstWhere('name', 'Gamma')['sides'] ?? null]);
    $is('newer ones', [200, true], [$ask($full, 'GET', '/store/news'), str_contains((string) json_encode($json('news')), '9.0.0')]);
    $far = function (array $more) use ($shop, $bare, $ask, $full, $json, $work, $put): string {
        $bare();
        $shop($more);
        $code = $ask($full, 'POST', '/mods/install', ['owner' => 'Maker', 'name' => 'Gamma']);
        $job = $code === 200 ? $work() : null;
        $bare();

        return $job === null ? "$code ".$json('stop') : "$job->status $job->note";
    };
    foreach (['http://gcdn.thunderstore.io/x', 'https://evil.test/x', 'https://127.0.0.1/x', '//169.254.169.254/x'] as $to) {
        $is("sent on to $to", 'failed store', $far(['/package/download/' => Http::response('', 302, ['Location' => $to])]));
    }
    $is('without a size', 'failed store', $far(['gcdn.thunderstore.io' => Http::response('', 200)]));
    $is('too large', 'failed fetch_large', $far(['gcdn.thunderstore.io' => Http::response('', 200, ['Content-Length' => '900000000000'])]));
    $is('half a file', 'failed fetch_failed', $far(['gcdn.thunderstore.io' => Http::response('', 200, ['Content-Length' => '5'])]));
    $is('no words but rubbish', '422 store', $far(['/api/experimental/' => Http::response('<html>', 200)]));
    $is('the shop is away', '422 store', $far(['/api/experimental/' => Http::response('', 503)]));
    $is('after all that it is still there', 'gamma', $text('BepInEx/plugins/Maker-Gamma/Gamma.dll'));
    $server->fresh()->forceFill(['startup' => 'export DOORSTOP_ENABLED=1; export DOORSTOP_TARGET_ASSEMBLY=./BepInEx/core/BepInEx.Preloader.dll; '.$line])->save();
    $server = $server->fresh();
    $power('start');
    $is('an egg with the loader', [200, true, ['Maker-Beta', 'Maker-Gamma']], [$ask($full, 'GET', '/mods'), $json('loads'), $booted()['plugins'] ?? null]);
    $bare();
    $shop(['gcdn.thunderstore.io' => Http::response('', 200, ['Content-Length' => '5'])]);
    $up = (int) (json_decode((string) json_encode(Pterodactyl\Facades\Daemon::server($server)->details()), true)['utilization']['uptime'] ?? 0);
    $is('one that cannot be fetched', [200, 'failed', 'fetch_failed', 'running'], [$ask($full, 'POST', '/mods/install', ['owner' => 'Maker', 'name' => 'Gamma'] + $now), ($job = $work())?->status, $job?->note, $state()]);
    $is('did not stop the game', true, (int) (json_decode((string) json_encode(Pterodactyl\Facades\Daemon::server($server)->details()), true)['utilization']['uptime'] ?? 0) > $up);
    $bare();
    $shop();
    $is('fetched, stopped, put in place, started', [200, 'done', 'gamma', 'running'], [$ask($full, 'POST', '/mods/install', ['owner' => 'Maker', 'name' => 'Gamma'] + $now), $work()?->status, $text('BepInEx/plugins/Maker-Gamma/Gamma.dll'), $state()]);
    $bare();
    $is('one that is on while it runs', [409, 'restart_needed'], [$ask($full, 'POST', '/mods/drop', ['id' => 'on/Maker-Gamma']), $json('stop')]);
    $is('turned with a restart', [200, 'done', ['Maker-Alpha', 'Maker-Beta', 'Maker-Gamma']], [$ask($full, 'PUT', '/mods', ['ids' => ['off/Maker-Alpha']] + $now), $work()?->status, $booted()['plugins'] ?? null]);
    $server->fresh()->forceFill(['startup' => $line])->save();
    $server = $server->fresh();

    // Restarts by themselves
    $set = fn (array $want, $who = null): int => $ask($who ?? $full, 'PUT', '/plan/restart', $want + ['on' => true, 'times' => ['05:00', '17:30'], 'days' => [1, 2, 3, 4, 5, 6, 7], 'zone' => 'Europe/Berlin', 'copy' => false, 'wait' => 0]);
    foreach ([['times' => ['25:00']], ['days' => [8]], ['zone' => 'Mars'], ['times' => []], ['days' => []], ['wait' => 7], ['times' => ['05:00', '05:00']], ['times' => array_fill(0, 13, '05:00')]] as $bad) {
        $is('no such plan '.json_encode($bad), 422, $set($bad));
    }
    $is('planned', [200, true, true], [$set([]), $json('next') > time(), $log('plan')]);
    $jobs = fn (): int => Job::query()->where('server_id', $server->id)->where('kind', 'planned')->count();
    $due = function (int $ago = 5) use ($server, $fresh): Plan {
        Plan::query()->whereKey($server->id)->update(['next_at' => time() - $ago]);
        Cache::lock('valheim:minute:'.$server->id)->forceRelease();
        $fresh();
        (new Look($server->id))->handle();

        return Plan::query()->find($server->id);
    };
    $until(fn (): bool => $state() === 'running', 30);
    $is('it is time', [true, 1, 'done', 'running'], [$due()->next_at > time(), $jobs(), $work()?->status, $state()]);
    $set(['copy' => true, 'wait' => 30]);
    $say('12/28/2026 10:00:00: Got handshake from client 76561190000000031', '12/28/2026 10:00:02: Got character ZDOID from Late : 555:1');
    $is('it waits for the last one', [true, 1], [$due()->next_at < time(), $jobs()]);
    $say('12/28/2026 10:10:00: Closing socket 76561190000000031');
    $is('and goes when nobody is left', [true, 2, 'done'], [$due()->next_at > time(), $jobs(), $work()?->status]);
    $ask($full, 'GET', '/worlds');
    $is('with a copy', 'plan', $json('copies.0.why'));
    $is('too late is left out', [true, 2], [$due(30 * 60 + 7200)->next_at > time(), $jobs()]);
    $is('without the right to copy', 403, (function () use ($helper, $mine, $set, $some): int {
        $helper->forceFill(['permissions' => array_values(array_diff($mine, ['ext.valheim.worlds']))])->save();
        $code = $set(['copy' => true], $some);
        $helper->forceFill(['permissions' => $mine])->save();

        return $code;
    })());
    $is('what was done', [200, 'planned'], [$ask($full, 'GET', '/plan'), $json('done.0.kind')]);

    // Reading on when nobody looks
    $is('keep reading', [200, true], [$ask($full, 'PUT', '/players/keep', ['on' => true]), Plan::query()->find($server->id)->keeps]);
    $say('12/28/2026 11:00:00: Got handshake from client 76561190000000041', '12/28/2026 11:00:02: Got character ZDOID from Night : 777:1');
    Cache::lock('valheim:minute:'.$server->id)->forceRelease();
    (new Look($server->id))->handle();
    $is('a name nobody saw', true, isset(Seen::query()->find($server->id)?->data['people']['76561190000000041']));
    $is('forget', [200, null], [$ask($full, 'POST', '/players/forget'), Seen::query()->find($server->id)]);

    // A person who may no longer: what they planned does not happen, nor is anything read in their name
    $set(['wait' => 0]);
    $boss->fresh()->forceFill(['permissions' => ['websocket.connect']])->save();
    $due();
    $job = $work();
    $is('no longer allowed', ['failed', 'rights', 'running'], [$job?->status, $job?->note, $state()]);
    $is('and said', true, in_array('person restart_failed', \ZrzurBot\Hand::$told, true));
    $is('no more reading', false, Plan::query()->find($server->id)->keeps);
    $boss->fresh()->forceFill(['permissions' => $rights])->save();
    $is('off', [200, null], [$ask($full, 'PUT', '/plan/restart', $plan), $json('next')]);

    // The limits are there, each kind with its own
    $limits = true;
    $codes = array_map(fn (): int => $ask($full, 'POST', '/players', ['list' => 'x']), range(1, 32));
    $is('a limit', true, in_array(429, $codes, true) || $waits > 0);
    $limits = false;
    $is('of its own', true, $ask($full, 'POST', '/worlds/copy', ['of' => '..']) === 404);
    $is('a server that is not this game', [200, false], (function () use ($server, $egg, $ask, $owner, $json): array {
        $old = [$server->fresh()->startup, $egg->name];
        $server->fresh()->forceFill(['startup' => 'python other.py'])->save();
        $egg->forceFill(['name' => 'valh other test'])->save();
        Cache::forget('valheim:egg:'.$server->egg_id);
        $code = $ask($owner, 'GET', '/here');
        $got = $json('fits');
        $egg->forceFill(['name' => $old[1]])->save();
        $server->fresh()->forceFill(['startup' => $old[0]])->save();

        return [$code, $got];
    })());
    // A deleted server leaves no row of ours behind.
    $number = $server->id;
    $clean();
    $is('nothing stays of a server', [0, 0, 0, 0], array_map(fn (string $table): int => DB::table("valheim_$table")->where('server_id', $number)->count(), ['jobs', 'plans', 'seen', 'past']));
} finally {
    $clean();
}
echo $wrong ? "$asked asked, $wrong wrong\n" : "$asked asked, 0 wrong\n";
exit($wrong ? 1 : 0);
