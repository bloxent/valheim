<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;

/** The settings of a server, as its start command says them. */
final class Sheet
{
    private readonly Command $command;

    /** Changes when somebody changes anything of it. */
    public readonly string $mark;

    public function __construct(private readonly Place $place)
    {
        $this->command = $place->command;
        $this->mark = hash('sha256', json_encode([$this->command->text(), $this->values()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE).config('app.key'));
    }

    /** Read from the database again. */
    public static function now(Place $place): self
    {
        return new self(Place::of($place->server->fresh() ?? throw new Refused('gone', 404), $place->files));
    }

    public function raw(string $id): ?string
    {
        return $this->command->value($id);
    }

    public function on(string $id): bool
    {
        return $this->raw($id) === '1';
    }

    /** The world the next start opens or makes. */
    public function world(): string
    {
        return $this->raw('world') ?: Facts::WORLD;
    }

    /** @return array<string, ?string> */
    public function values(): array
    {
        return array_combine($all = Facts::all(), array_map($this->raw(...), $all));
    }

    /** @return list<array<string, mixed>> */
    public function rows(User $user): array
    {
        $rows = [];
        foreach (Facts::GROUPS as $group => $ids) {
            foreach ($ids as $id) {
                $raw = $this->raw($id);
                $kind = Facts::kind($id);
                [$min, $max, $usual] = Facts::NUMBERS[$id] ?? [null, null, null];
                $choices = $kind === 'choice' ? Facts::choices($id) : [];
                // A word that is there and nobody here has heard of stays possible.
                $kind !== 'choice' || $raw === null || in_array($raw, $choices, true) || $choices[] = $raw;
                $rows[] = ['id' => $id, 'group' => $group, 'kind' => $kind, 'value' => $kind === 'secret' ? null : self::shown($kind, $raw), 'set' => (string) $raw !== '', 'usual' => $usual,
                    'min' => $min, 'max' => $max, 'choices' => $choices, 'open' => $this->command->open($id, $user), 'shut' => in_array($id, Facts::SHUT, true)];
            }
        }

        return $rows;
    }

    private static function shown(string $kind, ?string $raw): string|int|bool|null
    {
        return match ($kind) {
            'switch' => $raw === '1',
            'whole' => $raw !== null && preg_match('/^\d{1,9}$/D', $raw) === 1 ? (int) $raw : $raw,
            'choice' => (string) $raw,
            default => $raw,
        };
    }

    /** From the form to the command, or a refusal. */
    public function turn(string $id, mixed $value): string
    {
        throw_unless(in_array($id, Facts::all(), true), new Refused('unknown', 422, ['name' => mb_substr($id, 0, 60)]));
        throw_if(in_array($id, Facts::SHUT, true), new Refused('shut', 422, ['name' => $id]));
        $wrong = new Refused('value_of', 422, ['name' => $id]);
        switch (Facts::kind($id)) {
            case 'switch':
                throw_unless(is_bool($value), $wrong);

                return $value ? '1' : '0';
            case 'choice':
                // "Nothing chosen" is sent as an empty text, and the panel makes null of that.
                $value ??= '';
                throw_unless(is_string($value) && in_array($value, Facts::choices($id), true), $wrong);

                return $value;
            case 'whole':
                throw_unless(is_int($value), $wrong);
                [$min, $max] = Facts::NUMBERS[$id];
                throw_if($value < $min || $value > $max, new Refused('range', 422, ['name' => $id, 'min' => $min, 'max' => $max]));

                return (string) $value;
            default:
                throw_unless(is_string($value) && mb_check_encoding($value, 'UTF-8') && trim($value) === $value && $value !== '' && mb_strlen($value) <= 64 && preg_match('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{fffe}\x{ffff}]/u', $value) === 0, $wrong);
                $id !== 'world' || throw_unless(Worlds::named($value), $wrong);

                return $value;
        }
    }

    /**
     * Checked together: a new name can make the password of before one the game refuses.
     *
     * @param  array<string, string>  $raws
     * @return array{variables: array<string, string>, texts: array<string, string>, secret: list<string>}
     */
    public function plan(array $raws, ?User $user): array
    {
        $all = $raws + $this->values();
        if (array_intersect_key($raws, ['name' => 0, 'password' => 0, 'world' => 0, 'public' => 0]) !== [] && ($wrong = self::password($all['password'], $all['name'], $all['world'] ?: Facts::WORLD, $all['public'] !== '0')) !== null) {
            throw new Refused($wrong, 422);
        }

        return $this->command->plan($raws, $user);
    }

    /** Why the game would stop at once over this password. */
    public static function password(?string $password, ?string $name, ?string $world, bool $public = true): ?string
    {
        return match (true) {
            // Some run a server without a password that is in no list, for friends or with a mod for it. That is theirs to know.
            $password === null, $password === '' && ! $public => null,
            mb_strlen($password) < 5 => 'password_short',
            str_contains((string) $name, $password), str_contains((string) $world, $password) => 'password_inside',
            default => null,
        };
    }

    /** The same as work for a job, with what stood there when it was asked for. @param array<string, string> $raws @return array<string, mixed> */
    public function task(array $raws): array
    {
        // There may be a password among them, and jobs lie in the database of the panel.
        return ['type' => 'settings', 'sealed' => Crypt::encryptString(json_encode([$raws, array_intersect_key($this->values(), $raws)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))];
    }

    /** @param array{sealed: string} $do */
    public function carry(array $do, ?User $user): void
    {
        [$values, $was] = json_decode(Crypt::decryptString($do['sealed']), true, 8, JSON_THROW_ON_ERROR);
        foreach ($was as $id => $before) {
            // Somebody else changed the same setting meanwhile: theirs is not written over unseen.
            throw_unless(in_array($this->raw((string) $id), [$before, $values[$id] ?? null], true), new Refused('changed'));
        }
        $this->write($values, $user);
    }

    /** @param array<string, string> $raws */
    public function write(array $raws, ?User $user): void
    {
        $raws = array_filter($raws, fn (string $raw, string|int $id): bool => $raw !== $this->raw((string) $id), ARRAY_FILTER_USE_BOTH);
        if ($raws === []) {
            return;
        }
        $plan = $this->plan($raws, $user);
        Past::keep($this->place->server, $user, array_diff_key($this->values(), ['password' => 0, 'port' => 0]));
        $this->command->put($plan);
    }

    /** What would change if an earlier state came back. The password and what this person may not change stay as they are. @return array<string, string> */
    public function back(Past $past, User $user): array
    {
        $changes = [];
        foreach ($past->data as $id => $raw) {
            $id = (string) $id;
            if (in_array($id, Facts::all(), true) && $raw !== $this->raw($id) && $this->command->open($id, $user) && ($raw !== null || Facts::kind($id) === 'choice')) {
                $changes[$id] = (string) $raw;
            }
        }

        return $changes;
    }

    /** @param array<string, string> $raws @return array<string, mixed> */
    public function display(array $raws): array
    {
        return array_combine(array_keys($raws), array_map(fn (string $id, string $raw): mixed => self::shown(Facts::kind($id), $raw), array_keys($raws), $raws));
    }

    /** The names of settings, for the log. @param array<string, string> $raws */
    public static function names(array $raws): string
    {
        return Str::limit(implode(', ', array_keys($raws)), 150);
    }
}
