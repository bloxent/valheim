<?php

declare(strict_types=1);

namespace Valheim;

/**
 * The start command has no option for a seed. The game reads it from the small file of a world (.fwl), so a new world with a seed begins with such a file,
 * in the shape of the versions before 1.0, which the game takes over when it starts. The shape and the sum of the seed as a public reader of these files
 * describes them; tests/units.php compares both with files of real servers it publishes.
 */
final class Seed
{
    /** The oldest shape that holds everything needed and nothing more. */
    private const int SHAPE = 26;

    /** How the land is made. 2 since the Mistlands; with less the world would look as it did before them. */
    private const int LAND = 2;

    public const string WORD = '/^[A-Za-z0-9]{1,10}$/D';

    /** The number the game makes of the word. */
    public static function number(string $word): int
    {
        $sum = fn (int $sum, string $sign): int => (($sum << 5) + $sum & 0xFFFFFFFF) ^ ord($sign);
        $one = $other = 5381;
        for ($n = 0; $n < strlen($word); $n += 2) {
            $one = $sum($one, $word[$n]);
            if ($n + 1 < strlen($word)) {
                $other = $sum($other, $word[$n + 1]);
            }
        }
        // 32 bits at a time: the product would be too large for PHP's whole numbers.
        $times = 1566083941;
        $product = (($other & 0xFFFF) * $times + ((($other >> 16) * ($times & 0xFFFF) & 0xFFFF) << 16)) & 0xFFFFFFFF;
        $all = ($one + $product) & 0xFFFFFFFF;

        return $all > 0x7FFFFFFF ? $all - 0x1_0000_0000 : $all;
    }

    /** The small file of a new world. */
    public static function file(string $name, string $word, ?int $id = null, int $land = self::LAND): string
    {
        $text = function (string $text): string {
            // The length in steps of seven bits, as the game's own library writes it.
            for ($head = '', $left = strlen($text); $left > 0x7F; $left >>= 7) {
                $head .= chr($left & 0x7F | 0x80);
            }

            return $head.chr($left).$text;
        };
        $in = pack('V', self::SHAPE).$text($name).$text($word).pack('V', self::number($word) & 0xFFFFFFFF).pack('P', $id ?? random_int(1, PHP_INT_MAX)).pack('V', $land);

        return pack('V', strlen($in)).$in;
    }

    /** The seed of a world in the shape before 1.0. @return array{name: string, seed: string}|null null: not such a file */
    public static function read(string $file): ?array
    {
        $at = 8;
        $words = [];
        for ($n = 0; $n < 2; $n++) {
            for ($long = $shift = 0; ; $shift += 7) {
                if (! isset($file[$at]) || $shift > 14) {
                    return null;
                }
                $byte = ord($file[$at++]);
                $long |= ($byte & 0x7F) << $shift;
                if ($byte < 0x80) {
                    break;
                }
            }
            $word = substr($file, $at, $long);
            if (strlen($word) !== $long || $long > 200 || preg_match('/^[^\p{Cc}]*$/Du', $word) !== 1) {
                return null;
            }
            $words[] = $word;
            $at += $long;
        }
        $version = unpack('V', $file, 4)[1];

        return $version >= 9 && $version < 1000 && strlen($file) >= $at + 12 ? ['name' => $words[0], 'seed' => $words[1]] : null;
    }
}
