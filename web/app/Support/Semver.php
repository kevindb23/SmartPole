<?php

namespace App\Support;

/** Minimal semantic version comparison (major.minor.patch[-prerelease][+build], optional leading v). */
class Semver
{
    public static function normalize(string $v): string
    {
        return ltrim(trim($v), 'vV');
    }

    public static function isValid(string $v): bool
    {
        return (bool) preg_match('/^\d+(\.\d+){0,2}(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/', self::normalize($v));
    }

    /** -1, 0 or 1 */
    public static function compare(string $a, string $b): int
    {
        [$ac, $ap] = self::split($a);
        [$bc, $bp] = self::split($b);
        foreach ([0, 1, 2] as $i) {
            if ($ac[$i] !== $bc[$i]) {
                return $ac[$i] <=> $bc[$i];
            }
        }
        if ($ap === [] && $bp === []) {
            return 0;
        }
        if ($ap === []) {
            return 1; // a release is newer than its own prerelease
        }
        if ($bp === []) {
            return -1;
        }
        for ($i = 0, $n = max(count($ap), count($bp)); $i < $n; $i++) {
            if (! isset($ap[$i])) {
                return -1;
            }
            if (! isset($bp[$i])) {
                return 1;
            }
            $x = $ap[$i];
            $y = $bp[$i];
            $xn = ctype_digit($x);
            $yn = ctype_digit($y);
            if ($xn && $yn) {
                if ((int) $x !== (int) $y) {
                    return (int) $x <=> (int) $y;
                }
            } elseif ($xn !== $yn) {
                return $xn ? -1 : 1; // numeric identifiers sort before alphanumeric ones
            } elseif ($x !== $y) {
                return strcmp($x, $y) <=> 0;
            }
        }

        return 0;
    }

    /** @return array{0:array{int,int,int},1:array<int,string>} */
    private static function split(string $v): array
    {
        $v = explode('+', self::normalize($v), 2)[0];
        $pre = [];
        if (str_contains($v, '-')) {
            [$v, $p] = explode('-', $v, 2);
            $pre = $p === '' ? [] : explode('.', $p);
        }
        $parts = array_map('intval', explode('.', $v));
        while (count($parts) < 3) {
            $parts[] = 0;
        }

        return [[$parts[0], $parts[1], $parts[2]], $pre];
    }
}
