<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Support\Facades\Validator;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/**
 * The game has no settings file: all it is told stands in its start command. This reads that command, finds the variable of the egg behind each option,
 * and changes only what it understood. Everything else in the command stays to the letter.
 */
final class Command
{
    /** A variable with free options in it, by the names eggs give it. */
    private const string EXTRA = '/EXTRA|ADDITIONAL|ARGS|PARAM|MODIF|OPTION|FLAGS/i';

    /**
     * @param  array<string, string>  $texts  "" is the start command itself, the others are variables that stand alone in it and may hold options too
     * @param  array<string, string>  $values  name of a variable => value
     * @param  array<string, EggVariable>  $variables
     * @param  array<string, array<string, mixed>>  $found  what was found of our options, and in which text
     * @param  int|null  $behind  where the program ends in the start command; null: it is not named there, or not called in a way this page understands
     */
    private function __construct(private readonly Server $server, private readonly array $texts, private readonly array $values, private readonly array $variables, private readonly array $found, private readonly ?int $behind) {}

    public static function of(Server $server): self
    {
        $values = ['SERVER_PORT' => (string) $server->allocation?->port, 'SERVER_IP' => (string) $server->allocation?->ip, 'SERVER_MEMORY' => (string) $server->memory];
        $variables = [];
        foreach ($server->resolvedVariables() as $variable) {
            $values[$variable->env_variable] = (string) ($variable->server_value ?? $variable->default_value);
            $variables[$variable->env_variable] = $variable;
        }
        $texts = ['' => (string) $server->startup];
        [$found, $alone, $behind] = self::scan($texts['']);
        $found = array_map(fn (array $one): array => $one + ['in' => ''], $found);
        foreach ($alone as $name) {
            if (isset($variables[$name])) {
                $texts[$name] = $values[$name];
                $at = (int) strpos($texts[''], '{{'.$name);
                foreach (self::scan($values[$name], false)[0] as $id => $one) {
                    // Said twice, the game takes what stands behind.
                    if (! isset($found[$id]) || ($found[$id]['in'] === '' && $found[$id]['to'] <= $at)) {
                        $found[$id] = $one + ['in' => $name];
                    }
                }
            }
        }

        return new self($server, $texts, $values, $variables, $found, $behind);
    }

    /**
     * Where the game is called: the place of its name, and where that word ends. A start command may name the program in other places too, for the rights of
     * the file or its log. Null: it is called more than once, or inside a text for another shell.
     *
     * @return array{int, int}|null
     */
    private static function program(string $view): ?array
    {
        $calls = preg_match_all('/valheim_server[\w.]*["\']?\s+(?:["\']?-[A-Za-z]|\{\{)/', $view, $all, PREG_OFFSET_CAPTURE);
        $from = $calls === 0 ? strrpos($view, 'valheim_server') : $all[0][0][1];
        if ($from === false) {
            // Another program, a script for one, that is given the same options.
            return [0, 0];
        }
        if ($calls > 1) {
            return null;
        }
        // Which quotation mark is open there?
        $open = null;
        for ($n = 0; $n < $from; $n++) {
            if ($view[$n] === '\\' && $open !== "'") {
                $n++;
            } elseif ($open === null ? in_array($view[$n], ['"', "'"], true) : $view[$n] === $open) {
                $open = $open === null ? $view[$n] : null;
            }
        }
        preg_match('/\G[\w.]+/', $view, $word, 0, $from);
        $to = $from + strlen($word[0]);
        if ($open !== null && ($view[$to] ?? '') === $open) {
            return [$from, $to + 1];
        }

        return $open === '"' ? null : [$from, $to];
    }

    /**
     * Which of our options stand in a text, and where.
     *
     * @return array{0: array<string, array{raw: ?string, from: int, to: int, put: array{int, int}, bound: ?string, unclear: bool}>, 1: list<string>, 2: ?int} the second: variables that stand alone, the third: where the program ends, if it is named
     */
    public static function scan(string $text, bool $whole = true): array
    {
        $found = $alone = [];
        $names = array_flip(Facts::OPTIONS);
        $add = function (string $id, ?string $raw, int $from, int $to, ?array $put = null, ?string $bound = null, bool $unclear = false, string $yes = '1') use (&$found): void {
            $found[$id] = ['raw' => $raw, 'from' => $from, 'to' => $to, 'put' => $put ?? [$from, $to], 'bound' => $bound, 'unclear' => $unclear, 'yes' => $yes, 'all' => [...($found[$id]['all'] ?? []), [$from, $to]]];
        };
        // An option that only sometimes stands there, the way the usual egg does it for crossplay. Another program inside the command is not read.
        $view = (string) preg_replace_callback('/\$\((?:[^()"\']|"[^"]*"|\'[^\']*\'|\([^()]*\))*\)/', function (array $part) use ($add, $names): string {
            [$group, $at] = $part[0];
            if (preg_match('/^\$\(\s*\[{1,2}\s*"?\{\{\s*(\w+)\s*\}\}"?\s*(?:-eq|={1,2})\s*"?(1|true)"?\s*\]{1,2}\s*&&\s*echo\s+(?:-n\s+)?["\']?\s*-(\w+)\s*["\']?\s*;?\s*\)$/', $group, $one) === 1 && isset($names[strtolower($one[3])])) {
                $add($names[strtolower($one[3])], null, $at, $at + strlen($group), null, $one[1], yes: $one[2]);
            } else {
                preg_match_all('/(?<![\w-])-([a-z]+)\b/i', $group, $some);
                foreach ($some[1] as $name) {
                    isset($names[strtolower($name)]) && $add($names[strtolower($name)], null, $at, $at + strlen($group), null, null, true);
                }
            }

            return str_repeat(' ', strlen($group));
        }, $text, flags: PREG_OFFSET_CAPTURE);
        // What stands before the program is not said to the game.
        [, $behind] = $place = $whole ? self::program($view) : [0, 0];
        if ($place === null) {
            preg_match_all('/(?<![\w-])-([a-z]+)\b/i', $view, $some);
            foreach ($some[1] as $name) {
                isset($names[strtolower($name)]) && $add($names[strtolower($name)], null, 0, 0, null, null, true);
            }

            return [$found, [], null];
        }
        $view = str_repeat(' ', $behind).substr($view, $behind);
        preg_match_all('/(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|\{\{\s*\w+\s*\}\}|[^\s"\'>|;&])+|[>|;&]/', $view, $matches, PREG_OFFSET_CAPTURE);
        $words = [];
        foreach ($matches[0] as [$word, $at]) {
            if (preg_match('/^[>|;&]$/D', $word) === 1) {
                break;
            }
            $words[] = ['text' => $word, 'at' => $at, 'end' => $at + strlen($word)];
        }
        $value = fn (int $n): ?array => isset($words[$n]) && preg_match('/^-[A-Za-z]/', $words[$n]['text']) !== 1 ? $words[$n] : null;
        for ($n = 0; $n < count($words); $n++) {
            $word = $words[$n];
            if (preg_match('/^\{\{\s*(\w+)\s*\}\}$/D', $word['text'], $part) === 1) {
                $alone[] = $part[1];

                continue;
            }
            if (preg_match('/^-([A-Za-z]+)$/D', $word['text'], $part) !== 1) {
                continue;
            }
            $name = strtolower($part[1]);
            $next = $value($n + 1);
            if ($name === 'crossplay') {
                $add('crossplay', '1', $word['at'], $word['end']);
            } elseif ($name === 'modifier' && $next !== null && ($much = $value($n + 2)) !== null) {
                $kind = strtolower(self::bare($next['text']));
                isset(Facts::MODIFIERS[$kind]) && $add($kind, strtolower(self::bare($much['text'])), $word['at'], $much['end']);
                $n += 2;
            } elseif ($name === 'setkey' && $next !== null) {
                $kind = strtolower(self::bare($next['text']));
                in_array($kind, Facts::KEYS, true) && $add($kind, '1', $word['at'], $next['end']);
                $n++;
            } elseif (isset($names[$name])) {
                $add($names[$name], $next === null ? '' : self::bare($next['text']), $word['at'], $next['end'] ?? $word['end'], $next === null ? [$word['end'], $word['end']] : [$next['at'], $next['end']]);
                $next === null || $n++;
            }
        }

        return [$found, $alone, $behind ?: null];
    }

    private static function bare(string $word): string
    {
        return preg_match('/^(["\'])(.*)\1$/Ds', $word, $part) === 1 ? $part[2] : $word;
    }

    private function filled(string $raw): string
    {
        return (string) preg_replace_callback('/\{\{\s*(\w+)\s*\}\}|\$\{?(\w+)\}?/', fn (array $part): string => $this->values[$part[1] ?: $part[2]] ?? '', $raw);
    }

    public function has(string $id): bool
    {
        return isset($this->found[$id]);
    }

    /** What the game is told. Null: nothing, or something this page does not understand. */
    public function value(string $id): ?string
    {
        $one = $this->found[$id] ?? null;
        if ($one === null) {
            // The game shows itself in the list as long as nothing else is said.
            return Facts::kind($id) === 'switch' ? ($id === 'public' ? '1' : '0') : null;
        }
        if ($one['unclear']) {
            return null;
        }
        $value = $this->filled($one['bound'] !== null ? $this->values[$one['bound']] ?? '' : $one['raw']);

        return match (true) {
            // "true" is no 1 for a question that asks for a 1.
            $one['bound'] !== null => trim($value) === $one['yes'] ? '1' : '0',
            Facts::kind($id) === 'switch' => in_array(strtolower(trim($value)), ['1', 'true'], true) ? '1' : '0',
            Facts::kind($id) === 'choice' => strtolower(trim($value)),
            default => $value,
        };
    }

    public function text(): string
    {
        return $this->texts[''];
    }

    /** Whether the start command brings the mods up: it has to name their loader. */
    public function loads(): bool
    {
        return preg_match('/doorstop|bepinex/i', $this->texts['']) === 1;
    }

    /** The one variable that decides this value; null when it is written out, or put together from several. */
    private function variable(string $id): ?EggVariable
    {
        $one = $this->found[$id] ?? null;
        if ($one === null || $one['unclear']) {
            return null;
        }
        if ($one['bound'] !== null) {
            return $this->variables[$one['bound']] ?? null;
        }

        return preg_match('/^(?:\{\{\s*(\w+)\s*\}\}|\$\{(\w+)\}|\$(\w+))$/D', $one['raw'], $part) === 1 ? $this->variables[end($part)] ?? null : null;
    }

    private function mine(?EggVariable $variable, ?User $user): bool
    {
        return $variable !== null && $user !== null && $user->can('startup.update', $this->server) && ($user->root_admin || $variable->user_editable);
    }

    /** Where a rule of the world is written that has no variable of its own: a variable for free options if the egg has one, else the command. */
    private function home(?User $user): string
    {
        foreach (Facts::GROUPS['rules'] as $id) {
            if (isset($this->found[$id]) && ! $this->found[$id]['unclear'] && $this->variable($id) === null) {
                return $this->found[$id]['in'];
            }
        }
        foreach (array_keys($this->texts) as $name) {
            if ($name !== '' && preg_match(self::EXTRA, (string) $name) === 1 && $this->mine($this->variables[$name], $user)) {
                return (string) $name;
            }
        }

        return '';
    }

    /** May this person change it? What the owner of the panel wrote out in the command stays theirs, but for the rules of the world. */
    public function open(string $id, ?User $user): bool
    {
        if (in_array($id, Facts::SHUT, true) || $user === null || ! $user->can('startup.update', $this->server)) {
            return false;
        }
        $one = $this->found[$id] ?? null;
        if ($one !== null && ($one['unclear'] || $one['bound'] !== null || str_contains((string) $one['raw'], '{{') || str_contains((string) $one['raw'], '$'))) {
            return $this->mine($this->variable($id), $user);
        }
        $home = $one['in'] ?? (Facts::rule($id) ? $this->home($user) : '');
        if ($home !== '') {
            return $this->mine($this->variables[$home], $user);
        }

        return $this->anchor('') !== null && ($user->root_admin || (Facts::rule($id) && new ExtensionSettings('valheim')->get('rules') !== false));
    }

    /** Behind which place a new option goes. The preset has to come first: it writes over the modifiers before it. */
    private function anchor(string $in): ?int
    {
        foreach (['preset', 'world', 'name', 'port'] as $id) {
            $one = $this->found[$id] ?? null;
            if ($one !== null && $one['in'] === $in && ! $one['unclear'] && ($id !== 'preset' || $this->variable($id) !== null)) {
                return $one['to'];
            }
        }

        return $in !== '' ? 0 : $this->behind;
    }

    /** What the egg accepts for this value. */
    private static function fit(EggVariable $variable, string $value, bool $switch, ?string $yes = null): string
    {
        foreach ($switch ? ($value === '1' ? ($yes === null ? ['1', 'true'] : [$yes]) : ['0', 'false']) : [$value] as $way) {
            if (! Validator::make(['value' => $way], ['value' => $variable->rules])->fails()) {
                return $way;
            }
        }
        throw new Refused('variable', 422, ['name' => $variable->name]);
    }

    /** The start command goes through a shell. Between quotation marks a space and a bracket do no harm there. */
    private function safe(string $id, string $value): void
    {
        $one = $this->found[$id] ?? null;
        $text = $this->texts[$one['in'] ?? ''];
        $quoted = $one === null || preg_match('/^["\'].*["\']$/Ds', substr($text, $one['put'][0], $one['put'][1] - $one['put'][0])) === 1;
        // The same variable may stand in the command once more, without them.
        $variable = $this->variable($id);
        $quoted = $quoted && ($variable === null || self::covered($this->texts[''], $variable->env_variable));
        throw_if(preg_match($quoted ? '/["\'`$\\\\{};|&<>\x00-\x1f\x7f]/' : '/[\s"\'`$\\\\{};|&<>()\[\]#*?!~\x00-\x1f\x7f]/', $value) === 1 || str_starts_with($value, '-'), new Refused('signs', 422, ['name' => $id]));
    }

    /** How a rule of the world is said to the game. */
    private static function rule(string $id, string $value): string
    {
        return match (true) {
            $value === '', $value === '0' => '',
            $id === 'preset' => "-preset $value",
            isset(Facts::MODIFIERS[$id]) => "-modifier $id $value",
            default => "-setkey $id",
        };
    }

    /** Whether every place of a variable in a command lies between quotation marks. */
    public static function covered(string $text, string $name): bool
    {
        preg_match_all('/\\\\.|["\']|\{\{\s*'.$name.'\s*\}\}|\$\{?'.$name.'\b/s', $text, $all);
        $open = null;
        foreach ($all[0] as $one) {
            if ($one === '"' || $one === "'") {
                $open = $open === null ? $one : ($open === $one ? null : $open);
            } elseif ($one[0] !== '\\' && $open === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * What has to be written for these values. Everything is checked, nothing is changed yet.
     *
     * @param  array<string, string>  $values
     * @return array{variables: array<string, string>, texts: array<string, string>, secret: list<string>}
     */
    public function plan(array $values, ?User $user): array
    {
        $variables = $edits = $rules = $secret = [];
        foreach ($values as $id => $value) {
            $id = (string) $id;
            throw_unless($this->open($id, $user), new Refused('fixed', 403, ['name' => $id]));
            in_array(Facts::kind($id), ['text', 'secret'], true) && $this->safe($id, $value);
            if (($variable = $this->variable($id)) !== null) {
                $variables[$variable->env_variable] = self::fit($variable, $value, Facts::kind($id) === 'switch', $this->found[$id]['bound'] !== null ? $this->found[$id]['yes'] : null);
                Facts::kind($id) !== 'secret' || $secret[] = $variable->env_variable;
            } elseif (Facts::rule($id)) {
                $rules[$id] = $value;
            } else {
                $one = $this->found[$id] ?? null;
                $in = $one['in'] ?? '';
                $word = match (true) {
                    $id === 'crossplay' => $value === '1' ? '-crossplay' : '',
                    $one !== null => in_array(Facts::kind($id), ['text', 'secret'], true) ? "\"$value\"" : $value,
                    default => '-'.Facts::OPTIONS[$id].' '.(in_array(Facts::kind($id), ['text', 'secret'], true) ? "\"$value\"" : $value),
                };
                $edits[$in][] = $one === null ? [$this->anchor($in), $this->anchor($in), $word === '' ? '' : " $word"] : [...($id === 'crossplay' ? [$one['from'], $one['to']] : $one['put']), $word === '' || $one['put'][0] < $one['put'][1] ? $word : " $word"];
            }
        }
        if ($rules !== []) {
            $in = $this->home($user);
            $all = [];
            foreach (Facts::GROUPS['rules'] as $id) {
                $one = $this->found[$id] ?? null;
                if ($one !== null && $this->variable($id) === null && ! $one['unclear']) {
                    $is = (string) $this->value($id);
                    // One that stands somewhere else is changed where it stands. What is no plain word stays untouched, unless it is what was chosen.
                    if ($one['in'] !== $in || preg_match('/^\w*$/D', $is.$one['raw']) !== 1) {
                        foreach (isset($rules[$id]) ? $one['all'] : [] as $n => [$from, $to]) {
                            $edits[$one['in']][] = [$from, $to, $n === 0 ? self::rule($id, $rules[$id]) : ''];
                        }

                        continue;
                    }
                    foreach ($one['all'] as [$from, $to]) {
                        $edits[$in][] = [$from, $to, ''];
                    }
                    $all[$id] = $is;
                }
                $all[$id] = $rules[$id] ?? $all[$id] ?? '';
            }
            $words = array_values(array_filter(array_map(self::rule(...), array_keys($all), $all)));
            $at = $this->anchor($in) ?? 0;
            $words === [] || $edits[$in][] = [$at, $at, $in === '' ? ' '.implode(' ', $words) : implode(' ', $words).' '];
        }
        $texts = [];
        foreach ($edits as $in => $some) {
            $text = $this->texts[$in];
            // From behind, so that the places before stay where they are.
            usort($some, fn (array $one, array $other): int => [$other[0], $other[1]] <=> [$one[0], $one[1]]);
            foreach ($some as [$from, $to, $word]) {
                // An option that goes takes one of the spaces around it along.
                $to += $word === '' && $to > $from && ($text[$to] ?? ' ') === ' ' ? 1 : 0;
                $text = substr($text, 0, $from).$word.substr($text, $to);
            }
            $text = $in === '' ? $text : trim($text);
            if ($in === '') {
                throw_if(strlen($text) > 10_000, new Refused('command', 422));
                $texts[''] = $text;
            } else {
                $variables[$in] = self::fit($this->variables[$in], $text, false);
            }
        }

        return ['variables' => $variables, 'texts' => $texts, 'secret' => $secret];
    }

    /** @param array{variables: array<string, string>, texts: array<string, string>, secret: list<string>} $plan */
    public function put(array $plan): void
    {
        if (isset($plan['texts']['']) && $plan['texts'][''] !== $this->texts['']) {
            // Only over the command that was read: whoever changed it in the admin area meanwhile keeps their change.
            throw_unless(Server::query()->whereKey($this->server->id)->where('startup', $this->texts[''])->update(['startup' => $plan['texts']['']]) === 1, new Refused('changed'));
        }
        foreach ($plan['variables'] as $name => $value) {
            if ($value === $this->values[$name]) {
                continue;
            }
            $variable = $this->variables[$name];
            if (! in_array($name, $plan['secret'], true)) {
                app(UpdatesServerVariable::class)->update($this->server, $variable->id, $value);

                continue;
            }
            // The panel writes the old and the new value into the activity log, which more people may read than may see a password.
            ServerVariable::query()->updateOrCreate(['server_id' => $this->server->id, 'variable_id' => $variable->id], ['variable_value' => $value]);
            Activity::event('server:startup.edit')->subject($this->server, $variable)->property(['variable' => $name, 'old' => '***', 'new' => '***'])->log();
        }
    }
}
