<?php

declare(strict_types=1);

namespace Valheim;

/** The three lists of the game: one ID in a line. Comments and lines nobody here understands stay as they are. */
final class People
{
    public const array FILES = ['admin' => 'adminlist.txt', 'banned' => 'bannedlist.txt', 'permitted' => 'permittedlist.txt'];

    /** "Steam_76561198000000001", "Xbox_...", "V_..." since 1.0, or the bare Steam number of before. */
    public const string ID = '/^(?:[A-Za-z][A-Za-z0-9]{0,15}_[0-9A-Za-z]{3,64}|\d{17})$/D';

    private const int MOST = 2000;

    /** @var list<string> */
    private array $lines;

    private readonly string $end;

    public readonly bool $there;

    /** Changes when somebody changes the list. */
    public readonly string $mark;

    public function __construct(private readonly Place $place, private readonly string $list, ?string $text = null)
    {
        $text ??= $place->files->text($this->path());
        $this->there = $text !== null;
        $this->mark = md5((string) $text);
        $this->end = str_contains((string) $text, "\r\n") ? "\r\n" : "\n";
        $this->lines = $text === null || $text === '' ? [] : (preg_split('/\r?\n/', rtrim($text, "\r\n")) ?: []);
    }

    public function path(): string
    {
        return $this->place->home().'/'.self::FILES[$this->list];
    }

    public static function copies(string $list): string
    {
        return ServerFiles::OURS."/lists/$list";
    }

    private static function id(string $line): ?string
    {
        $line = trim($line, " \t\u{feff}");

        return preg_match(self::ID, $line) === 1 ? $line : null;
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_values(array_unique(array_filter(array_map(self::id(...), $this->lines), fn (?string $id): bool => $id !== null)));
    }

    /** The same person: a bare Steam number and the one with the word in front. */
    public static function same(string $one, string $other): bool
    {
        return preg_replace('/^Steam_/', '', $one) === preg_replace('/^Steam_/', '', $other);
    }

    public function add(string $id): bool
    {
        if (array_any($this->all(), fn (string $one): bool => self::same($one, $id))) {
            return false;
        }
        throw_if(count($this->all()) >= self::MOST, new Refused('too_many'));
        // A new file begins as the game itself begins it, so that people who open it know what it is.
        $this->lines = [...($this->lines ?: ["// One ID in each line"]), $id];

        return true;
    }

    public function drop(string $id): bool
    {
        $left = array_values(array_filter($this->lines, fn (string $line): bool => ($one = self::id($line)) === null || ! self::same($one, $id)));
        $changed = count($left) !== count($this->lines);
        $this->lines = $left;

        return $changed;
    }

    public function save(): void
    {
        Keep::put($this->place->files, $this->path(), implode($this->end, $this->lines).($this->lines === [] ? '' : $this->end), self::copies($this->list));
    }
}
