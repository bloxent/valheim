<?php

declare(strict_types=1);

namespace Valheim;

/** The settings of a mod as BepInEx writes them: sections, comments that say what a value may be, and "Key = value". Only values are changed. */
final class Cfg
{
    private const int MOST = 3000;

    /** @var list<string> */
    private readonly array $lines;

    /** @var array<int, array<string, mixed>> number of the line => what is known of it */
    public readonly array $rows;

    public readonly string $mark;

    public function __construct(string $text)
    {
        $this->mark = md5($text);
        $this->lines = explode("\n", $text);
        $rows = [];
        $section = '';
        $about = $facts = [];
        foreach ($this->lines as $n => $line) {
            $line = trim($line, "\r \t\u{feff}");
            if (preg_match('/^\[(.*)\]$/D', $line, $part) === 1) {
                [$section, $about, $facts] = [$part[1], [], []];
            } elseif (str_starts_with($line, '##')) {
                $about[] = trim(ltrim($line, '#'));
            } elseif (str_starts_with($line, '#')) {
                $line = trim(ltrim($line, '#'));
                if (preg_match('/^(Setting type|Default value|Acceptable values|Acceptable value range|Multiple values)\b[^:]*:?\s*(.*)$/D', $line, $part) === 1) {
                    $facts[$part[1]] = $part[2];
                }
            } elseif (preg_match('/^([^=]{1,200}?)\s*=\s?(.*)$/Ds', $line, $part) === 1) {
                throw_if(count($rows) >= self::MOST, new Refused('too_many'));
                $rows[$n] = self::row($section, $part[1], $part[2], $about, $facts);
                $about = $facts = [];
            }
        }
        $this->rows = $rows;
    }

    /** @param list<string> $about @param array<string, string> $facts @return array<string, mixed> */
    private static function row(string $section, string $key, string $value, array $about, array $facts): array
    {
        $type = $facts['Setting type'] ?? '';
        $several = isset($facts['Multiple values']);
        $choices = isset($facts['Acceptable values']) && ! $several ? array_values(array_filter(array_map(trim(...), explode(',', $facts['Acceptable values'])), fn (string $one): bool => $one !== '')) : [];
        $range = preg_match('/^From (-?[\d.]+(?:E[+-]?\d+)?) to (-?[\d.]+(?:E[+-]?\d+)?)$/iD', $facts['Acceptable value range'] ?? '', $part) === 1 ? [(float) $part[1], (float) $part[2]] : null;
        $kind = match (true) {
            preg_match('/passw|token|secret|webhook|api.?key/i', $key) === 1 => 'secret',
            $type === 'Boolean' => 'switch',
            preg_match('/^U?Int(?:16|32|64)$/D', $type) === 1 => 'whole',
            in_array($type, ['Single', 'Double', 'Decimal'], true) => 'number',
            $choices !== [] => 'choice',
            default => 'text',
        };
        in_array($value, $choices, true) || $kind !== 'choice' || $choices[] = $value;

        return ['section' => $section, 'key' => $key, 'kind' => $kind, 'value' => $value, 'usual' => $facts['Default value'] ?? null, 'about' => implode(' ', $about), 'choices' => $kind === 'choice' ? $choices : [],
            'some' => $several && isset($facts['Acceptable values']) ? $facts['Acceptable values'] : null, 'min' => $range[0] ?? null, 'max' => $range[1] ?? null];
    }

    /** For the page: without what must not be read. @return list<array<string, mixed>> */
    public function shown(): array
    {
        return array_map(fn (int $n, array $row): array => ['id' => $n] + ($row['kind'] === 'secret' ? ['value' => null, 'usual' => null, 'set' => $row['value'] !== ''] : ['set' => true]) + $row, array_keys($this->rows), $this->rows);
    }

    /** @param array<int|string, mixed> $values number of the line => text @return string the new file */
    public function with(array $values): string
    {
        $lines = $this->lines;
        foreach ($values as $n => $value) {
            $row = $this->rows[$n] ?? throw new Refused('unknown', 422, ['name' => mb_substr((string) $n, 0, 20)]);
            $wrong = new Refused('value_of', 422, ['name' => $row['key']]);
            throw_unless(is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 4000 && preg_match('/[\x00-\x08\x0a-\x1f\x7f\x{2028}\x{2029}]/u', $value) === 0, $wrong);
            throw_unless(match ($row['kind']) {
                'switch' => in_array($value, ['true', 'false'], true),
                'whole' => preg_match('/^-?\d{1,18}$/D', $value) === 1,
                'number' => preg_match('/^-?\d{1,15}(?:\.\d{1,10})?$/D', $value) === 1,
                'choice' => in_array($value, $row['choices'], true),
                default => true,
            }, $wrong);
            if ($row['min'] !== null && in_array($row['kind'], ['whole', 'number'], true) && ((float) $value < $row['min'] || (float) $value > $row['max'])) {
                throw new Refused('range', 422, ['name' => $row['key'], 'min' => $row['min'], 'max' => $row['max']]);
            }
            $end = str_ends_with($lines[$n], "\r") ? "\r" : '';
            $lines[$n] = substr($lines[$n], 0, (int) strpos($lines[$n], '=') + 1).' '.$value.$end;
        }

        return implode("\n", $lines);
    }
}
