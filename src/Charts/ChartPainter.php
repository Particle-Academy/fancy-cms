<?php

declare(strict_types=1);

namespace FancyCms\Charts;

use FinePrint\Render\Drawing;
use FinePrint\Render\Path;

/**
 * Draws a {@see ChartModel}. Lays the chart out from the measured width of its
 * text: title, legend, axis names, plot, labels, notes, top to bottom.
 *
 * @internal
 */
final class ChartPainter
{
    private const PAD = 14.0;

    private const LINE = 1.35;

    /** The least room for a plot that can still be read. */
    private const MIN_PLOT = 48.0;

    private readonly float $small;

    private readonly string $muted;

    private readonly string $rule;

    private readonly string $zero;

    /** @var list<string> notes written under the chart */
    private array $written = [];

    /**
     * @param  array{missing:string,incomplete:string,axisStart:string}  $labels
     */
    private function __construct(
        private readonly Drawing $d,
        private readonly ChartModel $m,
        private readonly string $text,
        private readonly string $background,
        private readonly float $size,
        private readonly array $labels,
    ) {
        $this->small = max(6.0, $size);
        $this->muted = CssColour::mix($text, $background, 0.82);
        $this->rule = CssColour::mix($text, $background, 0.16);
        $this->zero = CssColour::mix($text, $background, 0.5);
    }

    /**
     * @param  array{missing:string,incomplete:string,axisStart:string}  $labels
     * @return list<string> what was written under the chart
     *
     * @throws CannotDraw
     */
    public static function paint(Drawing $d, ChartModel $m, string $text, string $background, float $size, array $labels): array
    {
        $p = new self($d, $m, $text, $background, $size, $labels);
        $m->pie === null ? $p->cartesian() : $p->pie();

        return $p->written;
    }

    // ── the parts around the plot ────────────────────────────────────────────

    /** Draws title and legend, and returns the free box: left, top, right, bottom. */
    private function frame(array $entries): array
    {
        $m = $this->m;
        $left = self::PAD;
        $right = $this->d->width - self::PAD;
        $top = self::PAD;
        $bottom = $this->d->height - self::PAD;
        $width = $right - $left;
        foreach ([[$m->title, $this->size + 4, true, $this->text], [$m->subtitle, $this->size, false, $this->muted]] as [$text, $size, $bold, $colour]) {
            foreach ($text === '' ? [] : $this->wrap($text, $size, $width, $bold, 3) as $line) {
                $this->d->text($line, $left, $top + $size * 0.95, $size, $colour, bold: $bold);
                $top += $size * self::LINE;
            }
        }
        if ($top > self::PAD) {
            $top += 6;
        }

        foreach (array_reverse($this->written) as $note) {
            foreach (array_reverse($this->wrap($note, $this->small, $width, false, 3)) as $line) {
                $this->d->text($line, $left, $bottom - $this->small * 0.25, $this->small, $this->muted);
                $bottom -= $this->small * self::LINE;
            }
        }
        if ($this->written !== []) {
            $bottom -= 4;
        }

        if ($m->legend !== null) {
            if ($m->legendNames !== null) {
                $entries = array_values(array_filter($entries, static fn (array $e): bool => in_array($e[0], $m->legendNames, true)));
            }
            $rows = $this->legendRows($entries, $width);
            $height = count($rows) * $this->size * 1.6;
            $y = $m->legend === 'top' ? $top : $bottom - $height;
            foreach ($rows as [$rowWidth, $items]) {
                $x = $left + ($width - $rowWidth) / 2;
                foreach ($items as [$name, $colour, $itemWidth, $type]) {
                    $swatch = new Path;
                    $middle = $y + $this->size * 0.8;
                    if ($type === 'line') {
                        $swatch->moveTo($x - $this->size * 0.1, $middle);
                        $swatch->lineTo($x + $this->size * 0.9, $middle);
                        $this->d->stroke($swatch, $colour[0], 2.0, $colour[1]);
                        $this->d->fill(self::circle($x + $this->size * 0.4, $middle, 3.0), $colour[0], $colour[1]);
                    } elseif ($type === 'scatter') {
                        $this->d->fill(self::circle($x + $this->size * 0.4, $middle, $this->size * 0.4), $colour[0], $colour[1]);
                    } else {
                        $swatch->rect($x, $y + $this->size * 0.4, $this->size * 0.8, $this->size * 0.8);
                        $this->d->fill($swatch, $colour[0], $colour[1]);
                    }
                    $this->d->text($name, $x + $this->size * 1.2, $y + $this->size * 1.15, $this->size, $this->text);
                    $x += $itemWidth;
                }
                $y += $this->size * 1.6;
            }
            if ($rows !== []) {
                $m->legend === 'top' ? $top += $height + 6 : $bottom -= $height + 8;
            }
        }

        return [$left, $top, $right, $bottom];
    }

    /**
     * @param  list<array{0:string,1:array{0:string,1:float},2:string}>  $entries
     * @return list<array{0:float,1:list<array{0:string,1:array{0:string,1:float},2:float,3:string}>}>
     */
    private function legendRows(array $entries, float $width): array
    {
        $rows = [];
        $row = [];
        $used = 0.0;
        $seen = [];
        foreach ($entries as [$name, $colour, $type]) {
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $name = $this->fit($name, $this->size, $width - $this->size * 1.2);
            $item = $this->size * 2.6 + $this->w($name, $this->size);
            if ($row !== [] && $used + $item - $this->size * 1.4 > $width) {
                $rows[] = [$used - $this->size * 1.4, $row];
                $row = [];
                $used = 0.0;
            }
            $row[] = [$name, $colour, $item, $type];
            $used += $item;
        }
        if ($row !== []) {
            $rows[] = [$used - $this->size * 1.4, $row];
        }

        return $rows;
    }

    // ── charts with axes ─────────────────────────────────────────────────────

    private function cartesian(): void
    {
        $m = $this->m;
        $stacked = $this->stack();
        $scales = [];
        foreach ($m->axes as $i => $axis) {
            $scales[$i] = $this->scale($axis, $stacked, $i, false);
        }
        $baseScale = $m->baseAxis !== null ? $this->scale($m->baseAxis, $stacked, null, true) : null;
        $bars = array_filter($m->series, static fn (array $s): bool => $s['type'] === 'bar');
        if ($m->missing > 0 && ($bars !== [] || $m->incomplete)) {
            $this->written[] = $this->labels[$m->incomplete ? 'incomplete' : 'missing'];
        }

        [$left, $top, $right, $bottom] = $this->frame(array_map(static fn (array $s): array => [$s['name'], $s['type'] === 'line' ? $s['lineColour'] : $s['colour'], $s['type']], $m->series));
        $line = $this->small * self::LINE;
        $plot = $m->horizontal
            ? $this->sideways($scales, $baseScale, $left, $top, $right, $bottom, $line)
            : $this->upright($scales, $baseScale, $left, $top, $right, $bottom, $line);
        [$x0, $y0, $x1, $y1] = $plot;

        // From a base position and a value to the drawing.
        $count = $m->categories !== null ? max(1, count($m->categories)) : 0;
        $length = $m->horizontal ? $y1 - $y0 : $x1 - $x0;
        $edge = $m->edgeToEdge && $bars === [] && $count > 1;
        $band = $count > 0 ? ($edge ? $length / ($count - 1) : $length / $count) : 0.0;
        $along = function (float $at) use ($m, $baseScale, $band, $edge, $length): float {
            $p = $baseScale !== null ? ($at - $baseScale['min']) / ($baseScale['max'] - $baseScale['min']) * $length : ($edge ? $at * $band : ($at + 0.5) * $band);

            return $m->baseInverse ? $length - $p : $p;
        };
        $value = static fn (float $v, int $axis): float => ($v - $scales[$axis]['min']) / ($scales[$axis]['max'] - $scales[$axis]['min']);
        $point = static fn (float $at, float $v, int $axis): array => $m->horizontal
            ? [$x0 + $value($v, $axis) * ($x1 - $x0), $y1 - $along($at)]
            : [$x0 + $along($at), $y1 - $value($v, $axis) * ($y1 - $y0)];

        $this->bars($stacked, $band, $point, $scales);
        // The line at zero goes over the bars that stand on it.
        foreach ($scales as $i => $s) {
            if ($i === 0 && $s['min'] <= 0.0 && $s['max'] >= 0.0) {
                $p = new Path;
                if ($m->horizontal) {
                    $x = $x0 + $value(0.0, 0) * ($x1 - $x0);
                    $p->moveTo($x, $y0);
                    $p->lineTo($x, $y1);
                } else {
                    $y = $y1 - $value(0.0, 0) * ($y1 - $y0);
                    $p->moveTo($x0, $y);
                    $p->lineTo($x1, $y);
                }
                $this->d->stroke($p, $this->zero, 1.0);
            }
        }
        $this->lines($stacked, $band, $point, $scales);
        $this->labels($stacked, $band, $point);
    }

    /**
     * Each series' points with where they start and end: `[at, from, to, value, colour]`,
     * stacked like ECharts' `samesign`: values above and below zero pile up apart.
     *
     * @return list<list<array{0:float,1:float,2:?float,3:?float,4:?array{0:string,1:float}}>>
     */
    private function stack(): array
    {
        $piles = [];
        $out = [];
        foreach ($this->m->series as $s) {
            $points = [];
            foreach ($s['points'] as [$at, $v, $colour]) {
                $from = 0.0;
                $to = $v;
                if ($v !== null && $s['stack'] !== null) {
                    $key = $s['type'].'|'.$s['axis'].'|'.$s['stack'].'|'.$at.'|'.($v < 0 ? '-' : '+');
                    $from = $piles[$key] ?? 0.0;
                    $to = $from + $v;
                    $piles[$key] = $to;
                }
                $points[] = [$at, $from, $to, $v, $colour];
            }
            if ($s['type'] === 'line' && $this->m->categories !== null) {
                usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            }
            $out[] = $points;
        }

        return $out;
    }

    /**
     * An axis's range and ticks, by ECharts' rule: about five steps of 1, 2, 3, 5
     * or 10, from zero unless the axis says otherwise. An axis with bars or areas
     * always holds zero, or a note says where it starts.
     *
     * @return array{min:float,max:float,ticks:list<float>,texts:list<string>}
     */
    private function scale(array $axis, array $stacked, ?int $index, bool $base): array
    {
        $values = [];
        $solid = false;
        foreach ($this->m->series as $i => $s) {
            if (! $base && $s['axis'] !== $index) {
                continue;
            }
            $solid = $solid || (! $base && ($s['type'] === 'bar' || $s['area'] !== null));
            foreach ($stacked[$i] as [$at, , $to]) {
                if ($to !== null) {
                    $values[] = $base ? $at : $to;
                }
            }
        }
        $low = $values === [] ? 0.0 : min($values);
        $high = $values === [] ? 1.0 : max($values);
        foreach ([['min', $low < ($axis['min'] ?? -INF)], ['max', $high > ($axis['max'] ?? INF)]] as [$end, $outside]) {
            if ($outside) {
                throw new CannotDraw('unsupported', 'A value lies outside the '.$end.' the axis sets, and an image must not cut it off.');
            }
        }
        if (! $axis['scale'] || $solid) {
            $low = min($low, 0.0);
            $high = max($high, 0.0);
        }
        $min = $axis['min'] ?? $low;
        $max = $axis['max'] ?? $high;
        if ($max - $min <= 0.0) {
            if ($min === 0.0 && $max === 0.0) {
                $max = $axis['max'] ?? 1.0;
                $min = $max <= 0.0 ? -1.0 : 0.0;
            } else {
                $spread = abs($max) > 0.0 ? abs($max) / 2 : 1.0;
                $axis['max'] === null ? $max += $spread : $min -= $spread;
            }
        }
        if (! is_finite($max - $min) || $max - $min < 1e-200 || $max - $min < 1e-9 * max(abs($max), abs($min))) {
            throw new CannotDraw('unsupported', 'The values are too large, too small or too close together for an axis.');
        }
        $step = self::nice(($max - $min) / 5);
        $format = $axis['format'];
        for ($try = 0; ; $try++) {
            $from = $axis['min'] ?? floor($min / $step + 1e-9) * $step;
            $to = $axis['max'] ?? ceil($max / $step - 1e-9) * $step;
            $ticks = $axis['min'] !== null ? [$from] : [];
            for ($n = (int) ceil($from / $step - 1e-9), $i = 0; $n * $step <= $to + $step * 1e-6 && $i < 50; $n++, $i++) {
                if ($ticks === [] || $n * $step - end($ticks) > $step * 0.5) {
                    $ticks[] = $n * $step + 0.0;
                }
            }
            $texts = array_map(static fn (float $t): string => $format($t, $step), $ticks);
            // "$0, $0, $1, $1": the steps are finer than the format shows.
            if (count(array_unique($texts)) === count($texts) || $try >= 12) {
                break;
            }
            $step = self::nice($step * 1.6);
        }
        if ($solid && ($from > 0.0 || $to < 0.0)) {
            $this->written[] = str_replace('{value}', $format($from > 0.0 ? $from : $to, $step), $this->labels['axisStart']);
        }

        return ['min' => $from, 'max' => $to, 'ticks' => $ticks, 'texts' => $texts];
    }

    private static function nice(float $v): float
    {
        $power = 10.0 ** floor(log10($v));
        $f = $v / $power;

        return $power * match (true) {
            $f < 1.5 => 1,
            $f < 2.5 => 2,
            $f < 4 => 3,
            $f < 7 => 5,
            default => 10,
        };
    }

    /** Columns and lines: values up the side, the base along the bottom. Returns the plot box. */
    private function upright(array $scales, ?array $baseScale, float $left, float $top, float $right, float $bottom, float $line): array
    {
        $m = $this->m;
        $widths = array_map(fn (array $s): float => max(array_map(fn (string $t): float => $this->w($t, $this->small), $s['texts'])), $scales);
        $x0 = $left + ($m->axes[0]['show'] ? $widths[0] + 6 : 0);
        $x1 = $right - (isset($scales[1]) && $m->axes[1]['show'] ? $widths[1] + 6 : 0);
        if ($x1 - $x0 < self::MIN_PLOT) {
            throw new CannotDraw('too_small', 'The chart needs more width for its labels.');
        }
        $names = array_map(static fn (array $a): string => $a['name'], $m->axes);
        if (implode('', $names) !== '') {
            $half = isset($names[1]) && $names[0] !== '' && $names[1] !== '' ? ($right - $left) / 2 - 8 : $right - $left;
            $this->d->text($this->fit($names[0], $this->small, $half), $left, $top + $this->small, $this->small, $this->muted);
            if (isset($names[1])) {
                $this->d->text($this->fit($names[1], $this->small, $half), $right, $top + $this->small, $this->small, $this->muted, 'end');
            }
            $top += $line + 2;
        }
        $top += $this->small * ($this->outside() ? 1.5 : 0.5);
        if ($m->baseName !== '') {
            $this->d->text($this->fit($m->baseName, $this->small, $x1 - $x0), ($x0 + $x1) / 2, $bottom - $this->small * 0.25, $this->small, $this->muted, 'middle');
            $bottom -= $line;
        }

        // The base's labels: flat when they fit, slanted when they do not, then every second one, and so on.
        if ($m->categories !== null) {
            $places = $this->categoryLabels($x1 - $x0, $bottom - $top);
        } else {
            $places = $this->numberLabels($baseScale, $x1 - $x0);
            $x1 -= $places['over'];
        }
        $y1 = $bottom - ($m->baseShow ? $places['height'] + 6 : 0);
        if ($y1 - $top < self::MIN_PLOT) {
            throw new CannotDraw('too_small', 'The chart needs more height.');
        }
        foreach ($scales as $i => $s) {
            foreach ($s['ticks'] as $n => $tick) {
                $y = $y1 - ($tick - $s['min']) / ($s['max'] - $s['min']) * ($y1 - $top);
                if ($i === 0) {
                    $p = new Path;
                    $p->moveTo($x0, $y);
                    $p->lineTo($x1, $y);
                    $this->d->stroke($p, $this->rule, 1.0);
                }
                if ($m->axes[$i]['show']) {
                    $this->d->text($s['texts'][$n], $i === 0 ? $x0 - 6 : $x1 + 6, $y + $this->small * 0.35, $this->small, $this->muted, $i === 0 ? 'end' : 'start');
                }
            }
        }
        if ($m->baseShow) {
            $length = $x1 - $x0;
            foreach ($places['labels'] as [$at, $text]) {
                $x = $m->baseInverse ? $x1 - $at * $length : $x0 + $at * $length;
                if ($places['slant']) {
                    $this->d->text($text, $x + $this->small * 0.35, $y1 + $this->small * 1.1, $this->small, $this->muted, 'end', rotate: -45);
                } else {
                    $half = $this->w($text, $this->small) / 2;
                    $x = max(min($x, $this->d->width - 2 - $half), 2 + $half);
                    $this->d->text($text, $x, $y1 + 6 + $this->small * 0.85, $this->small, $this->muted, 'middle');
                }
            }
        }

        return [$x0, $top, $x1, $y1];
    }

    /** @return array{labels:list<array{0:float,1:string}>,slant:bool,height:float} positions from 0 to 1 */
    private function categoryLabels(float $length, float $room): array
    {
        $m = $this->m;
        $count = count($m->categories);
        $edge = $m->edgeToEdge && $count > 1 && array_filter($m->series, static fn (array $s): bool => $s['type'] === 'bar') === [];
        $cell = $edge ? $length / ($count - 1) : $length / $count;
        $at = static fn (int $i): float => $edge ? $i / ($count - 1) : ($i + 0.5) / $count;
        $widest = 0.0;
        foreach ($m->categories as $c) {
            $widest = max($widest, $this->w($c, $this->small));
        }
        $slant = $widest + 8 > $cell && $count > 1;
        $limit = $slant ? min($room * 0.4 / 0.75, 160.0) : max($cell, $count === 1 ? $length : 0) - 4;
        // A slanted label needs a line's height across; fewer are written when even that does not fit.
        $every = $slant ? max(1, (int) ceil($this->small * 1.5 / $cell)) : 1;
        if ($every > 1) {
            $m->notes[] = 'The axis names '.(int) ceil($count / $every).' of its '.$count.' categories; there is no room for more.';
        }
        $labels = [];
        $longest = 0.0;
        for ($i = 0; $i < $count; $i += $every) {
            $text = $this->fit($m->categories[$i], $this->small, $limit);
            $longest = max($longest, $this->w($text, $this->small));
            $labels[] = [$at($i), $text];
        }

        return ['labels' => $labels, 'slant' => $slant, 'height' => $slant ? $longest * 0.71 + $this->small * 0.9 : $this->small * 1.1];
    }

    /** @return array{labels:list<array{0:float,1:string}>,slant:bool,height:float,over:float} */
    private function numberLabels(array $scale, float $length): array
    {
        $labels = [];
        $end = -INF;
        foreach ($scale['ticks'] as $i => $tick) {
            $at = ($tick - $scale['min']) / ($scale['max'] - $scale['min']);
            $half = $this->w($scale['texts'][$i], $this->small) / 2;
            if ($at * $length - $half > $end) {
                $labels[] = [$at, $scale['texts'][$i]];
                $end = $at * $length + $half + 8;
            }
        }

        return ['labels' => $labels, 'slant' => false, 'height' => $this->small * 1.1, 'over' => $this->w(end($scale['texts']) ?: '', $this->small) / 2];
    }

    /** Bars that run sideways: categories down the side, values along the bottom. Returns the plot box. */
    private function sideways(array $scales, ?array $baseScale, float $left, float $top, float $right, float $bottom, float $line): array
    {
        $m = $this->m;
        if (isset($scales[1])) {
            throw new CannotDraw('unsupported', 'Two value axes under sideways bars cannot be drawn as an image.');
        }
        if ($m->baseName !== '') {
            $this->d->text($this->fit($m->baseName, $this->small, $right - $left), $left, $top + $this->small, $this->small, $this->muted);
            $top += $line + 2;
        }
        if ($m->axes[0]['name'] !== '') {
            $this->d->text($this->fit($m->axes[0]['name'], $this->small, $right - $left), ($left + $right) / 2, $bottom - $this->small * 0.25, $this->small, $this->muted, 'middle');
            $bottom -= $line;
        }
        $y1 = $bottom - ($m->axes[0]['show'] ? $this->small * 1.1 + 6 : 0);
        if ($y1 - $top < self::MIN_PLOT) {
            throw new CannotDraw('too_small', 'The chart needs more height.');
        }
        $count = count($m->categories);
        $cell = ($y1 - $top) / $count;
        $every = max(1, (int) ceil($this->small * 1.15 / $cell));
        if ($every > 1) {
            throw new CannotDraw('too_small', 'The chart needs more height for its '.$count.' bars.');
        }
        $limit = ($right - $left) * 0.4;
        $names = array_map(fn (string $c): string => $this->fit($c, $this->small, $limit), $m->categories);
        $x0 = $left + ($m->baseShow ? max(array_map(fn (string $t): float => $this->w($t, $this->small), $names)) + 8 : 0);
        $places = $this->numberLabels($scales[0], $right - $x0);
        $x1 = $right - max($places['over'], $this->outside() ? $this->widestLabel() + 8 : 0);
        if ($x1 - $x0 < self::MIN_PLOT) {
            throw new CannotDraw('too_small', 'The chart needs more width for its labels.');
        }
        foreach ($scales[0]['ticks'] as $tick) {
            $x = $x0 + ($tick - $scales[0]['min']) / ($scales[0]['max'] - $scales[0]['min']) * ($x1 - $x0);
            $p = new Path;
            $p->moveTo($x, $top);
            $p->lineTo($x, $y1);
            $this->d->stroke($p, $this->rule, 1.0);
        }
        foreach ($m->axes[0]['show'] ? $places['labels'] : [] as [$at, $text]) {
            $this->d->text($text, $x0 + $at * ($x1 - $x0), $y1 + 6 + $this->small * 0.85, $this->small, $this->muted, 'middle');
        }
        foreach ($m->baseShow ? $names : [] as $i => $name) {
            $middle = ($i + 0.5) * $cell;
            $this->d->text($name, $x0 - 8, ($m->baseInverse ? $top + $middle : $y1 - $middle) + $this->small * 0.35, $this->small, $this->muted, 'end');
        }

        return [$x0, $top, $x1, $y1];
    }

    private function bars(array $stacked, float $band, callable $point, array $scales): void
    {
        [$slots, $of, $wide, $gap] = $this->slots($band);
        foreach ($this->m->series as $i => $s) {
            if ($s['type'] !== 'bar') {
                continue;
            }
            $offset = ($of[$i] - ($slots - 1) / 2) * ($wide + $gap);
            foreach ($stacked[$i] as [$at, $from, $to, , $colour]) {
                if ($to === null || $to === $from) {
                    continue;
                }
                $range = $scales[$s['axis']];
                [$ax, $ay] = $point($at, max($range['min'], min($range['max'], $from)), $s['axis']);
                [$bx, $by] = $point($at, $to, $s['axis']);
                $p = new Path;
                if ($this->m->horizontal) {
                    $p->rect(min($ax, $bx), $ay + $offset - $wide / 2, abs($bx - $ax), $wide);
                } else {
                    $p->rect($ax + $offset - $wide / 2, min($ay, $by), $wide, abs($by - $ay));
                }
                $colour ??= $s['colour'];
                $this->d->fill($p, $colour[0], $colour[1]);
            }
        }
    }

    /** How the bars share a category: side by side, a stack in one place. @return array{0:int,1:array<int,int>,2:float,3:float} */
    private function slots(float $band): array
    {
        $keys = [];
        $of = [];
        foreach ($this->m->series as $i => $s) {
            if ($s['type'] === 'bar') {
                $key = $s['stack'] !== null ? 'stack|'.$s['axis'].'|'.$s['stack'] : 'series|'.$i;
                $keys[$key] ??= count($keys);
                $of[$i] = $keys[$key];
            }
        }
        $slots = max(1, count($keys));
        $wide = min(96.0, $band * 0.8 / ($slots + 0.15 * ($slots - 1)));

        return [$slots, $of, $wide, $wide * 0.15];
    }

    private function lines(array $stacked, float $band, callable $point, array $scales): void
    {
        $under = [];
        foreach ($this->m->series as $i => $s) {
            if ($s['type'] === 'bar') {
                continue;
            }
            // A stacked area stands on the line below it, and its lower edge has that line's shape.
            $pile = $s['axis'].'|'.$s['stack'];
            $floor = $s['stack'] !== null && isset($under[$pile]) ? $under[$pile] : ['smooth' => false, 'step' => null];
            $under[$pile] = $s;
            $runs = [];
            $run = [];
            foreach ($stacked[$i] as [$at, $from, $to, , $colour]) {
                if ($to === null) {
                    if (! $s['connect'] && $run !== []) {
                        $runs[] = $run;
                        $run = [];
                    }

                    continue;
                }
                $range = $scales[$s['axis']];
                $run[] = ['p' => $point($at, $to, $s['axis']), 'z' => $point($at, max($range['min'], min($range['max'], $from)), $s['axis']), 'colour' => $colour];
            }
            if ($run !== []) {
                $runs[] = $run;
            }
            foreach ($s['type'] === 'line' ? $runs : [] as $run) {
                $tops = array_column($run, 'p');
                if ($s['area'] !== null && count($run) > 1) {
                    $p = new Path;
                    $p->moveTo(...$run[0]['z']);
                    $p->lineTo(...$tops[0]);
                    $this->through($p, $tops, $s);
                    $this->through($p, array_reverse(array_column($run, 'z')), $floor, true);
                    $p->close();
                    $this->d->fill($p, $s['area'][0], $s['area'][1]);
                }
                if ($s['width'] > 0 && count($run) > 1) {
                    $p = new Path;
                    $p->moveTo(...$tops[0]);
                    $this->through($p, $tops, $s);
                    $this->d->stroke($p, $s['lineColour'][0], $s['width'], $s['lineColour'][1], $s['dash'], round: $s['dash'] === []);
                }
            }
            $count = array_sum(array_map(count(...), $runs));
            $crowded = $s['type'] === 'line' && $count > 1 && $band > 0 && $band < ($s['symbol'] ?? 0) * 1.5;
            foreach ($runs as $run) {
                foreach ($run as ['p' => [$x, $y], 'colour' => $colour]) {
                    // A value between two gaps has no line, so it always gets its dot.
                    $dot = $s['type'] === 'scatter' || count($run) === 1 || ($s['symbol'] !== null && ! $crowded);
                    $radius = max($s['type'] === 'scatter' ? 1.0 : 2.0, ($s['symbol'] ?? 6.0) / 2);
                    if (! $dot) {
                        continue;
                    }
                    $colour ??= $s['colour'];
                    $this->d->fill(self::circle($x, $y, $radius), $colour[0], $s['type'] === 'scatter' ? $colour[1] * 0.85 : $colour[1]);
                }
            }
        }
    }

    /**
     * A line through the points, from the path's current point.
     *
     * @param  list<array{0:float,1:float}>  $points
     */
    private function through(Path $p, array $points, array $s, bool $back = false): void
    {
        if ($back) {
            $p->lineTo(...$points[0]);
        }
        $n = count($points);
        $sideways = $this->m->horizontal;
        for ($i = 1; $i < $n; $i++) {
            [$ax, $ay] = $points[$i - 1];
            [$bx, $by] = $points[$i];
            if ($s['step'] !== null) {
                $step = $back ? ['start' => 'end', 'end' => 'start', 'middle' => 'middle'][$s['step']] : $s['step'];
                // ECharts' names: `start` turns at the first point, `end` at the second.
                $turn = match ($step) {
                    'start' => 0.0,
                    'end' => 1.0,
                    default => 0.5,
                };
                if ($sideways) {
                    $y = $ay + ($by - $ay) * $turn;
                    $p->lineTo($ax, $y);
                    $p->lineTo($bx, $y);
                } else {
                    $x = $ax + ($bx - $ax) * $turn;
                    $p->lineTo($x, $ay);
                    $p->lineTo($x, $by);
                }
                $p->lineTo($bx, $by);
            } elseif ($s['smooth'] && $n > 2) {
                // Never past the points it joins, so a curve cannot show a value that is not there.
                $slope = static function (int $k) use ($points, $n, $sideways): float {
                    if ($k <= 0 || $k >= $n - 1) {
                        return 0.0;
                    }
                    [$u, $v] = $sideways ? [1, 0] : [0, 1];
                    $d1 = $points[$k][$u] - $points[$k - 1][$u];
                    $d2 = $points[$k + 1][$u] - $points[$k][$u];
                    if ($d1 == 0.0 || $d2 == 0.0) {
                        return 0.0;
                    }
                    $s1 = ($points[$k][$v] - $points[$k - 1][$v]) / $d1;
                    $s2 = ($points[$k + 1][$v] - $points[$k][$v]) / $d2;

                    return $s1 * $s2 <= 0 ? 0.0 : 2 * $s1 * $s2 / ($s1 + $s2);
                };
                if ($sideways) {
                    $h = ($by - $ay) / 3;
                    $p->curveTo($ax + $slope($i - 1) * $h, $ay + $h, $bx - $slope($i) * $h, $by - $h, $bx, $by);
                } else {
                    $h = ($bx - $ax) / 3;
                    $p->curveTo($ax + $h, $ay + $slope($i - 1) * $h, $bx - $h, $by - $slope($i) * $h, $bx, $by);
                }
            } else {
                $p->lineTo($bx, $by);
            }
        }
    }

    /** Whether a value is written past the end of what it belongs to. */
    private function outside(): bool
    {
        foreach ($this->m->series as $s) {
            if ($s['label'] !== null && ! ($s['type'] === 'bar' && str_starts_with($s['label']['position'], 'inside'))) {
                return true;
            }
        }

        return false;
    }

    private function widestLabel(): float
    {
        $widest = 0.0;
        foreach ($this->m->series as $s) {
            foreach ($s['label'] !== null ? $s['points'] : [] as [$at, $v]) {
                $widest = max($widest, $v === null ? 0.0 : $this->w($s['label']['format']($v, $this->m->categories[(int) $at] ?? ''), $this->small));
            }
        }

        return $widest;
    }

    private function labels(array $stacked, float $band, callable $point): void
    {
        [$slots, $of, $wide, $gap] = $this->slots($band);
        $sideways = $this->m->horizontal;
        foreach ($this->m->series as $i => $s) {
            if ($s['label'] === null) {
                continue;
            }
            $where = $s['label']['position'];
            foreach ($stacked[$i] as [$at, $from, $to, $v, $colour]) {
                if ($to === null) {
                    continue;
                }
                $text = $s['label']['format']($v, $this->m->categories[(int) $at] ?? '');
                // The mark's box: a bar's rectangle, or a dot.
                [$x, $y] = $point($at, $to, $s['axis']);
                if ($s['type'] === 'bar') {
                    $offset = ($of[$i] - ($slots - 1) / 2) * ($wide + $gap);
                    [$ax, $ay] = $point($at, $from, $s['axis']);
                    $box = $sideways ? [min($x, $ax), $y + $offset - $wide / 2, max($x, $ax), $y + $offset + $wide / 2] : [$x + $offset - $wide / 2, min($y, $ay), $x + $offset + $wide / 2, max($y, $ay)];
                } else {
                    $half = ($s['symbol'] ?? 0.0) / 2;
                    $box = [$x - $half, $y - $half, $x + $half, $y + $half];
                }
                $cx = ($box[0] + $box[2]) / 2;
                $cy = ($box[1] + $box[3]) / 2 + $this->small * 0.35;
                if ($s['type'] === 'bar' && str_starts_with($where, 'inside')) {
                    $fits = $box[2] - $box[0] >= $this->w($text, $this->small) + 2 && $box[3] - $box[1] >= $this->small;
                    $fill = $colour ?? $s['colour'];
                    $on = CssColour::mix($fill[0], $this->background, $fill[1]);
                    // Text wider or taller than its bar is written on a plate of the page's colour.
                    $ink = $fits ? (CssColour::contrast('#ffffff', $on) >= CssColour::contrast('#111827', $on) ? '#ffffff' : '#111827') : $this->text;
                    if (! $fits) {
                        $plate = new Path;
                        $plate->rect($cx - $this->w($text, $this->small) / 2 - 2, $cy - $this->small * 0.9, $this->w($text, $this->small) + 4, $this->small * 1.15);
                        $this->d->fill($plate, $this->background, 0.85);
                    }
                    $this->d->text($text, $cx, $cy, $this->small, $ink, 'middle');

                    continue;
                }
                if (! in_array($where, ['top', 'bottom', 'left', 'right'], true)) {
                    $where = $sideways && $s['type'] === 'bar' ? ($v < 0 ? 'left' : 'right') : ($v < 0 && $s['type'] === 'bar' ? 'bottom' : 'top');
                }
                match ($where) {
                    'left' => $this->d->text($text, $box[0] - 5, $cy, $this->small, $this->text, 'end'),
                    'right' => $this->d->text($text, $box[2] + 5, $cy, $this->small, $this->text),
                    'bottom' => $this->d->text($text, $cx, $box[3] + $this->small * 1.1, $this->small, $this->text, 'middle'),
                    default => $this->d->text($text, $cx, $box[1] - 5, $this->small, $this->text, 'middle'),
                };
            }
        }
    }

    // ── pie ──────────────────────────────────────────────────────────────────

    private function pie(): void
    {
        $m = $this->m;
        $pie = $m->pie;
        if ($m->incomplete) {
            $this->written[] = $this->labels['incomplete'];
        }
        [$left, $top, $right, $bottom] = $this->frame(array_map(static fn (array $s): array => [$s['name'], $s['colour'], 'pie'], $pie['slices']));
        $sum = array_sum(array_column($pie['slices'], 'value'));
        $texts = [];
        $widest = 0.0;
        $line = $this->small * self::LINE;
        foreach ($pie['slices'] as $i => $s) {
            $texts[$i] = $pie['label'] === null ? '' : $this->fit($pie['label']($s['value'], $s['name'], $s['value'] / $sum), $this->small, ($right - $left) * 0.3);
            $widest = max($widest, $this->w($texts[$i], $this->small));
        }
        $room = $widest > 0 ? $widest + 26 : 0;
        $radius = min(($bottom - $top) / 2 * $pie['outer'] / 0.75, ($bottom - $top) / 2 - ($widest > 0 ? $line * 0.6 : 0), ($right - $left) / 2 - $room);
        if ($radius < self::MIN_PLOT / 2) {
            throw new CannotDraw('too_small', 'The chart needs more room.');
        }
        $inner = $radius * $pie['inner'] / $pie['outer'];
        $cx = ($left + $right) / 2;
        $cy = ($top + $bottom) / 2;
        $turn = $pie['clockwise'] ? 1.0 : -1.0;
        // Angles on the screen, where y grows down.
        $angle = -deg2rad($pie['start']);
        $sides = [[], []];
        foreach ($pie['slices'] as $i => $s) {
            $sweep = $turn * $s['value'] / $sum * 2 * M_PI;
            if ($s['value'] > 0) {
                $p = self::ring($cx, $cy, $inner, $radius, $angle, $sweep);
                $this->d->fill($p, $s['colour'][0], $s['colour'][1], evenOdd: true);
                if (count($pie['slices']) > 1 && abs($sweep) < 2 * M_PI - 1e-6) {
                    $edge = new Path;
                    $edge->moveTo($cx + $inner * cos($angle), $cy + $inner * sin($angle));
                    $edge->lineTo($cx + $radius * cos($angle), $cy + $radius * sin($angle));
                    $cuts[] = $edge;
                }
            }
            if ($texts[$i] !== '') {
                $middle = $angle + $sweep / 2;
                $sides[cos($middle) >= 0 ? 1 : 0][] = ['angle' => $middle, 'y' => $cy + ($radius + 10) * sin($middle), 'text' => $texts[$i], 'colour' => $s['colour']];
            }
            $angle += $sweep;
        }
        foreach ($cuts ?? [] as $edge) {
            $this->d->stroke($edge, $this->background, 1.5);
        }
        foreach ($sides as $side => $labels) {
            if (count($labels) * $line > $bottom - $top) {
                throw new CannotDraw('too_small', 'The chart needs more height for the names of its slices.');
            }
            usort($labels, static fn (array $a, array $b): int => $a['y'] <=> $b['y']);
            // Move labels apart: down from the top, then back up from the bottom.
            $floor = $top + $line / 2;
            foreach ($labels as $i => $l) {
                $labels[$i]['y'] = $floor = max($l['y'], $floor);
                $floor += $line;
            }
            $ceiling = $bottom - $line / 2;
            for ($i = count($labels) - 1; $i >= 0; $i--) {
                $labels[$i]['y'] = $ceiling = min($labels[$i]['y'], $ceiling);
                $ceiling -= $line;
            }
            $way = $side === 1 ? 1 : -1;
            foreach ($labels as $l) {
                $x = $cx + $way * ($radius + 16);
                $p = new Path;
                $p->moveTo($cx + $radius * cos($l['angle']), $cy + $radius * sin($l['angle']));
                $p->lineTo($cx + ($radius + 8) * cos($l['angle']), $cy + ($radius + 8) * sin($l['angle']));
                $p->lineTo($x, $l['y']);
                $this->d->stroke($p, $l['colour'][0], 1.0, $l['colour'][1]);
                $this->d->text($l['text'], $x + $way * 4, $l['y'] + $this->small * 0.35, $this->small, $this->text, $side === 1 ? 'start' : 'end');
            }
        }
    }

    // ── shapes ───────────────────────────────────────────────────────────────

    private static function circle(float $x, float $y, float $r): Path
    {
        $p = new Path;
        $p->moveTo($x + $r, $y);
        self::arc($p, $x, $y, $r, 0.0, 2 * M_PI);
        $p->close();

        return $p;
    }

    private static function ring(float $x, float $y, float $inner, float $outer, float $start, float $sweep): Path
    {
        $p = new Path;
        $whole = abs($sweep) >= 2 * M_PI - 1e-9;
        $p->moveTo($x + $outer * cos($start), $y + $outer * sin($start));
        self::arc($p, $x, $y, $outer, $start, $sweep);
        if ($whole) {
            $p->close();
            if ($inner > 0) {
                $p->moveTo($x + $inner * cos($start), $y + $inner * sin($start));
                self::arc($p, $x, $y, $inner, $start, $sweep);
                $p->close();
            }

            return $p;
        }
        $p->lineTo($x + $inner * cos($start + $sweep), $y + $inner * sin($start + $sweep));
        if ($inner > 0) {
            self::arc($p, $x, $y, $inner, $start + $sweep, -$sweep);
        }
        $p->close();

        return $p;
    }

    /** An arc from the path's current point, as cubic curves of at most a quarter turn. */
    private static function arc(Path $p, float $x, float $y, float $r, float $start, float $sweep): void
    {
        $n = max(1, (int) ceil(abs($sweep) / (M_PI / 2) - 1e-9));
        $step = $sweep / $n;
        $k = 4 / 3 * tan($step / 4) * $r;
        for ($i = 0; $i < $n; $i++) {
            $a = $start + $i * $step;
            $b = $a + $step;
            $p->curveTo(
                $x + $r * cos($a) - $k * sin($a), $y + $r * sin($a) + $k * cos($a),
                $x + $r * cos($b) + $k * sin($b), $y + $r * sin($b) - $k * cos($b),
                $x + $r * cos($b), $y + $r * sin($b),
            );
        }
    }

    // ── text ─────────────────────────────────────────────────────────────────

    private function w(string $text, float $size, bool $bold = false): float
    {
        return $text === '' ? 0.0 : Drawing::textWidth($text, $size, $bold);
    }

    /** The text, or its start with an ellipsis and a note when it is wider than there is room for. */
    private function fit(string $text, float $size, float $width, bool $bold = false): string
    {
        if ($this->w($text, $size, $bold) <= $width) {
            return $text;
        }
        $low = 0;
        $high = mb_strlen($text);
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            $this->w(rtrim(mb_substr($text, 0, $middle)).'…', $size, $bold) <= $width ? $low = $middle : $high = $middle - 1;
        }
        $this->m->notes['shortened'] = 'Some labels are shortened to fit.';

        return rtrim(mb_substr($text, 0, $low)).'…';
    }

    /** @return list<string> */
    private function wrap(string $text, float $size, float $width, bool $bold, int $most): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $next = $line === '' ? $word : $line.' '.$word;
            if ($line !== '' && $this->w($next, $size, $bold) > $width) {
                $lines[] = $line;
                $next = $word;
            }
            $line = $next;
        }
        $lines[] = $line;
        if (count($lines) > $most) {
            $lines = [...array_slice($lines, 0, $most - 1), implode(' ', array_slice($lines, $most - 1))];
        }

        return array_map(fn (string $l): string => $this->fit($l, $size, $width, $bold), $lines);
    }
}
