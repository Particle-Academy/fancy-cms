<?php

declare(strict_types=1);

namespace FancyCms\Charts;

/**
 * A CSS colour as `#rrggbb` and an opacity. Reads hex, rgb(), hsl(), oklch(),
 * the basic colour names, and var() against a set of variables. Anything else
 * (color-mix(), lab(), ...) is null, so the caller can say so.
 *
 * @internal
 */
final class CssColour
{
    private const NAMES = [
        'black' => '#000000', 'white' => '#ffffff', 'red' => '#ff0000', 'green' => '#008000', 'blue' => '#0000ff',
        'yellow' => '#ffff00', 'orange' => '#ffa500', 'purple' => '#800080', 'pink' => '#ffc0cb', 'brown' => '#a52a2a',
        'gray' => '#808080', 'grey' => '#808080', 'silver' => '#c0c0c0', 'maroon' => '#800000', 'olive' => '#808000',
        'lime' => '#00ff00', 'aqua' => '#00ffff', 'cyan' => '#00ffff', 'teal' => '#008080', 'navy' => '#000080',
        'fuchsia' => '#ff00ff', 'magenta' => '#ff00ff', 'gold' => '#ffd700', 'tomato' => '#ff6347', 'coral' => '#ff7f50',
        'crimson' => '#dc143c', 'indigo' => '#4b0082', 'violet' => '#ee82ee', 'steelblue' => '#4682b4', 'skyblue' => '#87ceeb',
        'royalblue' => '#4169e1', 'dodgerblue' => '#1e90ff', 'seagreen' => '#2e8b57', 'darkgreen' => '#006400', 'darkblue' => '#00008b',
        'darkred' => '#8b0000', 'darkorange' => '#ff8c00', 'lightgray' => '#d3d3d3', 'lightgrey' => '#d3d3d3', 'darkgray' => '#a9a9a9',
        'darkgrey' => '#a9a9a9', 'slategray' => '#708090', 'slategrey' => '#708090', 'rebeccapurple' => '#663399',
    ];

    /**
     * @param  array<string,string>  $variables  `--name` => value
     * @return ?array{0:string,1:float} `#rrggbb` and an opacity from 0 to 1
     */
    public static function parse(mixed $value, array $variables = [], int $depth = 0): ?array
    {
        if (! is_string($value) || strlen($value) > 256 || $depth > 8) {
            return null;
        }
        $v = strtolower(trim($value));
        if (isset(self::NAMES[$v])) {
            return [self::NAMES[$v], 1.0];
        }
        if ($v === 'transparent') {
            return ['#000000', 0.0];
        }
        if (preg_match('/\A#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})\z/', $v) === 1) {
            $hex = substr($v, 1);
            if (strlen($hex) < 6) {
                $hex = implode('', array_map(static fn (string $c): string => $c.$c, str_split($hex)));
            }

            return ['#'.substr($hex, 0, 6), strlen($hex) === 8 ? hexdec(substr($hex, 6)) / 255 : 1.0];
        }
        if (preg_match('/\Avar\(\s*(--[a-z0-9_-]+)\s*(?:,(.*))?\)\z/s', $v, $m) === 1) {
            $found = isset($variables[$m[1]]) ? self::parse($variables[$m[1]], $variables, $depth + 1) : null;

            return $found ?? (isset($m[2]) ? self::parse($m[2], $variables, $depth + 1) : null);
        }
        if (preg_match('/\A(rgba?|hsla?|oklch)\(([^()]*)\)\z/', $v, $m) !== 1) {
            return null;
        }
        $parts = preg_split('/[\s,\/]+/', trim($m[2]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) !== 3 && count($parts) !== 4) {
            return null;
        }
        $alpha = isset($parts[3]) ? self::number($parts[3], 1.0) : 1.0;
        if ($m[1] === 'oklch') {
            $n = [self::number($parts[0], 1.0), self::number($parts[1], 0.4), self::angle($parts[2])];
        } elseif (str_starts_with($m[1], 'hsl')) {
            $n = [self::angle($parts[0]), self::number($parts[1], 1.0, true), self::number($parts[2], 1.0, true)];
        } else {
            $n = [self::number($parts[0], 255.0), self::number($parts[1], 255.0), self::number($parts[2], 255.0)];
        }
        if ($alpha === null || in_array(null, $n, true)) {
            return null;
        }
        $rgb = match (true) {
            $m[1] === 'oklch' => self::oklch(...$n),
            str_starts_with($m[1], 'hsl') => self::hsl(...$n),
            default => [$n[0] / 255, $n[1] / 255, $n[2] / 255],
        };

        return [self::hex($rgb), max(0.0, min(1.0, $alpha))];
    }

    /** The WCAG contrast of two `#rrggbb` colours, 1 to 21. */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** `$over` at an opacity on top of `$under`. */
    public static function mix(string $over, string $under, float $opacity): string
    {
        $o = self::channels($over);
        $u = self::channels($under);

        return self::hex(array_map(static fn (float $x, float $y): float => $y + ($x - $y) * $opacity, $o, $u));
    }

    /** A number or a percentage of $whole; `$bare` also takes a bare number as a percentage (hsl's modern form). */
    private static function number(string $s, float $whole, bool $bare = false): ?float
    {
        if (preg_match('/\A([+-]?(?:\d+\.?\d*|\.\d+))(%?)\z/', $s, $m) !== 1) {
            return $s === 'none' ? 0.0 : null;
        }

        return $m[2] === '%' || $bare ? (float) $m[1] / 100 * $whole : (float) $m[1];
    }

    private static function angle(string $s): ?float
    {
        if (preg_match('/\A([+-]?(?:\d+\.?\d*|\.\d+))(deg|rad|turn)?\z/', $s, $m) !== 1) {
            return $s === 'none' ? 0.0 : null;
        }

        return (float) $m[1] * match ($m[2] ?? '') {
            'rad' => 180 / M_PI,
            'turn' => 360.0,
            default => 1.0,
        };
    }

    /** @return list<float> */
    private static function hsl(float $h, float $s, float $l): array
    {
        $s = max(0.0, min(1.0, $s));
        $l = max(0.0, min(1.0, $l));
        $h = fmod(fmod($h, 360.0) + 360.0, 360.0);
        $a = $s * min($l, 1 - $l);
        $f = static function (float $n) use ($h, $l, $a): float {
            $k = fmod($n + $h / 30, 12.0);

            return $l - $a * max(-1.0, min($k - 3, 9 - $k, 1.0));
        };

        return [$f(0.0), $f(8.0), $f(4.0)];
    }

    /** @return list<float> CSS Color 4's OKLCH to sRGB, clipped to the gamut */
    private static function oklch(float $l, float $c, float $h): array
    {
        $a = $c * cos(deg2rad($h));
        $b = $c * sin(deg2rad($h));
        $x = ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $y = ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $z = ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return array_map(static fn (float $v): float => $v <= 0.0031308 ? 12.92 * $v : 1.055 * $v ** (1 / 2.4) - 0.055, [
            4.0767416621 * $x - 3.3077115913 * $y + 0.2309699292 * $z,
            -1.2684380046 * $x + 2.6097574011 * $y - 0.3413193965 * $z,
            -0.0041960863 * $x - 0.7034186147 * $y + 1.7076147010 * $z,
        ]);
    }

    /** @param list<float> $rgb from 0 to 1 */
    private static function hex(array $rgb): string
    {
        return '#'.implode('', array_map(static fn (float $v): string => sprintf('%02x', (int) round(max(0.0, min(1.0, $v)) * 255)), $rgb));
    }

    /** @return list<float> */
    private static function channels(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255];
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(static fn (float $v): float => $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, self::channels($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
