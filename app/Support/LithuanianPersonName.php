<?php

namespace App\Support;

/**
 * Lithuanian dative and genitive forms used in director's orders.
 */
final class LithuanianPersonName
{
    public static function dative(string $fullName): string
    {
        return self::mapWords($fullName, self::wordDative(...));
    }

    public static function genitive(string $fullName): string
    {
        return self::mapWords($fullName, self::wordGenitive(...));
    }

    public static function positionDative(?string $position): string
    {
        $position = self::normalizePosition($position);
        if ($position === '') {
            return '';
        }

        $words = preg_split('/\s+/u', $position) ?: [];
        $last = array_pop($words);
        $words[] = self::wordDative((string) $last);

        return implode(' ', $words);
    }

    public static function positionDativeFor(?string $position, string $employeeName): string
    {
        $position = self::normalizePosition($position);
        if ($position !== '' && self::looksFemale($employeeName)) {
            $position = self::femininePosition($position);
        }

        return self::positionDative($position);
    }

    public static function looksFemale(string $fullName): bool
    {
        $parts = preg_split('/\s+/u', trim($fullName)) ?: [];
        $first = mb_strtolower((string) ($parts[0] ?? ''));
        $last = mb_strtolower((string) ($parts[array_key_last($parts)] ?? ''));

        return str_ends_with($last, 'ė')
            || str_ends_with($first, 'a')
            || str_ends_with($first, 'ė');
    }

    private static function femininePosition(string $position): string
    {
        $words = preg_split('/\s+/u', $position) ?: [];
        $last = (string) array_pop($words);
        $lower = mb_strtolower($last);

        if (str_ends_with($lower, 'as')) {
            $last = mb_substr($last, 0, mb_strlen($last) - 2).'ė';
        } elseif (str_ends_with($lower, 'ius')) {
            $last = mb_substr($last, 0, mb_strlen($last) - 3).'ė';
        } elseif (str_ends_with($lower, 'ys')) {
            $last = mb_substr($last, 0, mb_strlen($last) - 2).'ė';
        }

        $words[] = $last;

        return implode(' ', $words);
    }

    public static function normalizePosition(?string $position): string
    {
        $position = trim(preg_replace('/\s+/u', ' ', (string) $position) ?? '');
        if ($position === '') {
            return '';
        }

        if (preg_match('/^vyr\.?\s*buhalter/iu', $position) === 1) {
            return 'vyr. buhalterė';
        }

        return mb_strtolower($position);
    }

    private static function mapWords(string $fullName, callable $map): string
    {
        $parts = preg_split('/\s+/u', trim($fullName)) ?: [];
        $mapped = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $mapped[] = $map($part);
            }
        }

        return implode(' ', $mapped);
    }

    private static function wordDative(string $word): string
    {
        $lower = mb_strtolower($word);

        if (str_ends_with($lower, 'ienė')) {
            return self::replaceEnding($word, 4, 'ienei');
        }
        if (str_ends_with($lower, 'aitė')) {
            return self::replaceEnding($word, 4, 'aitei');
        }
        if (str_ends_with($lower, 'ytė')) {
            return self::replaceEnding($word, 3, 'ytei');
        }
        if (str_ends_with($lower, 'utė')) {
            return self::replaceEnding($word, 3, 'utei');
        }
        if (str_ends_with($lower, 'tis')) {
            return self::replaceEnding($word, 3, 'čiui');
        }
        if (str_ends_with($lower, 'dis')) {
            return self::replaceEnding($word, 3, 'džiui');
        }
        if (str_ends_with($lower, 'as')) {
            return self::replaceEnding($word, 2, 'ui');
        }
        if (str_ends_with($lower, 'is') || str_ends_with($lower, 'ys')) {
            return self::replaceEnding($word, 2, 'iui');
        }
        if (str_ends_with($lower, 'us')) {
            return self::replaceEnding($word, 2, 'ui');
        }
        if (str_ends_with($lower, 'ė')) {
            return self::replaceEnding($word, 1, 'ei');
        }
        if (str_ends_with($lower, 'a')) {
            return self::replaceEnding($word, 1, 'ai');
        }

        return $word;
    }

    private static function wordGenitive(string $word): string
    {
        $lower = mb_strtolower($word);

        if (str_ends_with($lower, 'ienė') || str_ends_with($lower, 'aitė') || str_ends_with($lower, 'ė')) {
            return self::replaceEnding($word, 1, 'ės');
        }
        if (str_ends_with($lower, 'tis')) {
            return self::replaceEnding($word, 3, 'čio');
        }
        if (str_ends_with($lower, 'dis')) {
            return self::replaceEnding($word, 3, 'džio');
        }
        if (str_ends_with($lower, 'as')) {
            return self::replaceEnding($word, 2, 'o');
        }
        if (str_ends_with($lower, 'is') || str_ends_with($lower, 'ys')) {
            return self::replaceEnding($word, 2, 'io');
        }
        if (str_ends_with($lower, 'us')) {
            return self::replaceEnding($word, 2, 'aus');
        }
        if (str_ends_with($lower, 'a')) {
            return self::replaceEnding($word, 1, 'os');
        }

        return $word;
    }

    private static function replaceEnding(string $word, int $drop, string $ending): string
    {
        $stem = mb_substr($word, 0, mb_strlen($word) - $drop);
        $originalEnding = mb_substr($word, mb_strlen($word) - $drop);
        if ($originalEnding !== '' && mb_strtoupper($originalEnding) === $originalEnding) {
            $ending = mb_strtoupper($ending);
        }

        return $stem.$ending;
    }
}
