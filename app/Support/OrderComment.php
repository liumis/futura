<?php

namespace App\Support;

class OrderComment
{
    /**
     * @param  iterable<int|string, mixed>  $notes
     */
    public static function merge(?string $existing, iterable $notes): ?string
    {
        $parts = [];
        $existing = trim((string) $existing);

        if ($existing !== '') {
            $parts[] = $existing;
        }

        foreach ($notes as $note) {
            $note = trim((string) $note);
            if ($note === '') {
                continue;
            }

            $seen = false;
            foreach ($parts as $part) {
                if (strcasecmp($part, $note) === 0 || str_contains($part, $note)) {
                    $seen = true;
                    break;
                }
            }

            if (! $seen) {
                $parts[] = $note;
            }
        }

        return $parts === [] ? null : implode("\n", $parts);
    }

    public static function normalize(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value !== '' ? $value : null;
    }
}
