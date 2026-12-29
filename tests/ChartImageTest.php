<?php

declare(strict_types=1);

use FancyCms\Charts\ChartImage;
use FancyCms\Charts\ChartImageResult;
use FancyCms\Charts\CssColour;

const CHART_1 = '7c3aed';
const CHART_2 = '0f766e';

/** @return array{w:int,h:int,rows:list<string>} the image's pixels, as hex colours six characters each */
function chartPixels(ChartImageResult $r): array
{
    expect($r->reason)->toBeNull()->and($r->message)->toBeNull();
    ['w' => $w, 'h' => $h] = unpack('Nw/Nh', $r->png, 16);
    $raw = gzuncompress(substr($r->png, 41, unpack('N', $r->png, 33)[1]));
    $rows = [];
    for ($y = 0; $y < $h; $y++) {
        expect($raw[$y * ($w * 3 + 1)])->toBe("\0");
        $rows[] = bin2hex(substr($raw, $y * ($w * 3 + 1) + 1, $w * 3));
    }

    return ['w' => $w, 'h' => $h, 'rows' => $rows];
}

/**
 * The rectangles of one colour that stand side by side, left to right, each as
 * [left, top, right, bottom]. Marks under $least pixels wide (a legend, a dot) are left out.
 */
function chartBars(ChartImageResult $r, string $colour, int $least = 30): array
{
    $p = chartPixels($r);
    $bars = [];
    $open = null;
    for ($x = 0; $x <= $p['w']; $x++) {
        $runs = [];
        for ($y = 0; $x < $p['w'] && $y < $p['h']; $y++) {
            if (substr($p['rows'][$y], $x * 6, 6) === $colour) {
                $last = count($runs) - 1;
                // A line or its dot may cross a bar; a legend's square is further away.
                if ($last >= 0 && $y - $runs[$last][1] <= 20) {
                    $runs[$last][1] = $y;
                } else {
                    $runs[] = [$y, $y];
                }
            }
        }
        usort($runs, static fn (array $a, array $b): int => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
        [$top, $bottom] = $runs[0] ?? [null, null];
        if ($open !== null && ($top === null || abs($open[1] - $top) > 1 || abs($open[3] - $bottom) > 1)) {
            if ($open[2] - $open[0] + 1 >= $least) {
                $bars[] = $open;
            }
            $open = null;
        }
        if ($top !== null) {
            $open = $open === null ? [$x, $top, $x, $bottom] : [$open[0], min($open[1], $top), $x, max($open[3], $bottom)];
        }
    }

    return $bars;
}

function chartHeights(array $bars): array
{
    return array_map(static fn (array $b): int => $b[3] - $b[1] + 1, $bars);
}

function chartNode(array $props): array
{
    return ['type' => 'chart', 'props' => $props + ['title' => 'A chart', 'kind' => 'column', 'categories' => ['Jan 2030', 'Feb 2030', 'Mar 2030'], 'series' => [12000, 48500, 31000]]];
}

function echartNode(array $option, array $props = []): array
{
    return ['type' => 'echart', 'props' => $props + ['title' => 'A chart', 'option' => $option + ['xAxis' => ['type' => 'category', 'data' => ['a', 'b', 'c']], 'yAxis' => []]]];
}

it('draws columns as tall as their values, in the size and density asked for', function (): void {
    $r = ChartImage::render(chartNode(['format' => 'currency', 'currency' => 'USD', 'decimals' => 0]), options: ['width' => 500, 'density' => 2]);
    $p = chartPixels($r);
    expect([$r->width, $r->height, $p['w'], $p['h']])->toBe([500, 320, 1000, 640]);

    $heights = chartHeights(chartBars($r, CHART_1));
    expect($heights)->toHaveCount(3)
        ->and($heights[0] / $heights[1])->toEqualWithDelta(12000 / 48500, 0.01)
        ->and($heights[2] / $heights[1])->toEqualWithDelta(31000 / 48500, 0.01);
});

it('hangs values below zero under the same line the others stand on', function (): void {
    $bars = chartBars(ChartImage::render(chartNode(['series' => [-38000, -1500, 21000]])), CHART_1);
    expect($bars)->toHaveCount(3)
        ->and($bars[0][1])->toEqualWithDelta($bars[2][3], 4)
        ->and($bars[1][1])->toEqualWithDelta($bars[2][3], 4)
        ->and(($bars[0][3] - $bars[0][1]) / ($bars[2][3] - $bars[2][1]))->toEqualWithDelta(38 / 21, 0.03);
});

it('reads dataset rows by encode, with columns and a line on one axis', function (): void {
    $option = [
        'dataset' => ['source' => [['bucket' => 'Jan 2030', 'forecast' => 0, 'target' => 50000], ['bucket' => 'Feb 2030', 'forecast' => 48500, 'target' => 50000], ['bucket' => 'Mar 2030', 'forecast' => 71000, 'target' => 50000]]],
        'legend' => ['bottom' => 0], 'tooltip' => ['trigger' => 'axis'], 'xAxis' => ['type' => 'category'], 'yAxis' => ['type' => 'value', 'name' => '$'],
        'series' => [['type' => 'bar', 'name' => 'Forecast', 'encode' => ['x' => 'bucket', 'y' => 'forecast']], ['type' => 'line', 'name' => 'Target', 'encode' => ['x' => 'bucket', 'y' => 'target']]],
    ];
    $node = echartNode($option, ['title' => 'Forecast against target', 'summary' => 'Forecast as columns, the target as a line.', 'height' => 340]);
    $r = ChartImage::render($node);
    $bars = chartBars($r, CHART_1);
    // January's forecast is zero: two columns, and the line where 50,000 is on their scale.
    expect($bars)->toHaveCount(2)
        ->and(chartHeights($bars)[0] / chartHeights($bars)[1])->toEqualWithDelta(48500 / 71000, 0.02)
        ->and($r->height)->toBe(340)
        ->and($r->alt)->toBe('Forecast against target. Forecast as columns, the target as a line.')
        ->and($r->notes)->toBe([]);
    $line = [];
    foreach (chartPixels($r)['rows'] as $y => $row) {
        if (substr_count($row, CHART_2) > 200) {
            $line[] = $y;
        }
    }
    $base = $bars[1][3];
    expect(($base - array_sum($line) / count($line)) / ($base - $bars[1][1]))->toEqualWithDelta(50000 / 71000, 0.02);

    // A published page's objects, and PHP's empty lists for empty objects, draw the same bytes.
    expect(ChartImage::render(json_decode(json_encode($node)))->png)->toBe($r->png);
    $node['props']['option']['legend'] = [];
    expect(ChartImage::render($node)->png)->toBe($r->png);
});

it('draws the edges: weeks of zero, one period, nothing but zeros', function (): void {
    $weeks = array_map(static fn (int $i): string => date('j M Y', 1893888000 + $i * 604800), range(0, 12));
    $r = ChartImage::render(chartNode(['categories' => $weeks, 'series' => [0, 0, 0, 1200, 0, 0, 0, 0, 4100, 0, 0, 0, 0]]));
    expect(chartBars($r, CHART_1))->toHaveCount(2)->and($r->notes)->toBe([]);

    $one = chartBars(ChartImage::render(chartNode(['categories' => ['Q1'], 'series' => [5]])), CHART_1);
    expect($one)->toHaveCount(1)->and($one[0][2] - $one[0][0])->toBeLessThanOrEqual(2 * 96);

    expect(chartBars(ChartImage::render(chartNode(['series' => [0, 0, 0], 'format' => 'currency', 'decimals' => 0])), CHART_1))->toBe([]);
});

it('refuses values too small or too large for an axis instead of failing', function (array $values): void {
    $r = ChartImage::render(chartNode(['categories' => ['a', 'b'], 'series' => $values]));
    expect($r->drawn())->toBeFalse()->and($r->reason)->toBe('unsupported')->and($r->message)->toContain('for an axis');
})->with([
    'next to nothing' => [[5e-324, 0]],
    'past what a number holds' => [[1.7e308, -1.7e308]],
]);

it('has no image and says so when there is nothing to draw', function (array $node): void {
    $r = ChartImage::render($node);
    expect($r->drawn())->toBeFalse()->and($r->png)->toBeNull()->and($r->reason)->toBe('empty')->and($r->message)->not->toBe('')->and($r->alt)->toBe('A chart');
})->with([
    'no rows' => [chartNode(['categories' => [], 'series' => []])],
    'no data yet' => [chartNode(['series' => null])],
    'only gaps' => [chartNode(['series' => [['name' => 'A', 'data' => [null, null, null]]]])],
    'an echart with no rows' => [echartNode(['xAxis' => ['type' => 'category'], 'dataset' => ['source' => []], 'series' => [['type' => 'bar', 'encode' => ['x' => 'a', 'y' => 'b']]]])],
    'an echart with no series' => [echartNode(['series' => []])],
    'an echart with no option' => [['type' => 'echart', 'props' => ['title' => 'A chart']]],
    'a pie of zeros' => [chartNode(['kind' => 'pie', 'series' => [0, 0, 0]])],
]);

it('shows a missing value as a gap, never as zero, and says a total is incomplete', function (): void {
    $gap = ChartImage::render(chartNode(['kind' => 'line', 'series' => [['name' => 'A', 'data' => [5, null, 5]]]]));
    // Two dots and no line between them.
    $wide = array_filter(chartPixels($gap)['rows'], static fn (string $row): bool => substr_count($row, CHART_1) > 40);
    expect($wide)->toBe([])->and($gap->notes)->toBe([]);

    $columns = ChartImage::render(chartNode(['series' => [['name' => 'A', 'data' => [5, null, 5]]]]));
    expect($columns->notes)->toBe([ChartImage::LABELS['missing']])->and($columns->alt)->toBe('A chart. '.ChartImage::LABELS['missing']);

    $stack = fn (array $b): array => echartNode(['series' => [['type' => 'bar', 'stack' => 's', 'data' => [1, 2, 3]], ['type' => 'bar', 'stack' => 's', 'data' => $b]]]);
    expect(ChartImage::render($stack([1, null, 1]))->notes)->toBe([ChartImage::LABELS['incomplete']])
        ->and(ChartImage::render($stack([1, 0, 1]))->notes)->toBe([]);

    $pie = ChartImage::render(echartNode(['series' => [['type' => 'pie', 'data' => [['name' => 'x', 'value' => 1], ['name' => 'y', 'value' => null]]]]]), options: ['labels' => ['incomplete' => 'Unvollständig.']]);
    expect($pie->notes)->toBe(['Unvollständig.']);
});

it('stacks values above and below zero apart', function (): void {
    $r = ChartImage::render(echartNode(['series' => [
        ['type' => 'bar', 'stack' => 's', 'data' => [10, 10, 10]], ['type' => 'bar', 'stack' => 's', 'data' => [20, 20, 20]], ['type' => 'bar', 'stack' => 's', 'data' => [-10, -10, -10]],
    ]]));
    $a = chartBars($r, CHART_1);
    $b = chartBars($r, CHART_2);
    $c = chartBars($r, 'c2410c');
    expect(chartHeights($b)[0] / chartHeights($a)[0])->toEqualWithDelta(2.0, 0.06)
        ->and($b[0][3])->toBeLessThanOrEqual($a[0][1])
        ->and($c[0][1])->toBeGreaterThanOrEqual($a[0][3])
        ->and($b[0][0])->toBe($a[0][0]);
});

it('starts bars at zero, or the image says where the axis starts', function (): void {
    $scaled = ChartImage::render(echartNode(['yAxis' => ['scale' => true], 'series' => [['type' => 'bar', 'data' => [90, 100, 95]]]]));
    $heights = chartHeights(chartBars($scaled, CHART_1));
    expect($heights[0] / $heights[1])->toEqualWithDelta(0.9, 0.01)->and($scaled->notes)->toBe([]);

    $cut = ChartImage::render(echartNode(['yAxis' => ['min' => 80], 'series' => [['type' => 'bar', 'data' => [90, 100, 95]]]]));
    expect($cut->notes)->toBe(['The axis starts at 80, not at zero.'])->and($cut->alt)->toEndWith('The axis starts at 80, not at zero.');
    // A line on the same axis says nothing false about its length.
    expect(ChartImage::render(echartNode(['yAxis' => ['min' => 80], 'series' => [['type' => 'line', 'data' => [90, 100, 95]]]]))->notes)->toBe([]);
});

it('draws a pie by share, clockwise from the top', function (): void {
    $r = ChartImage::render(chartNode(['kind' => 'pie', 'categories' => ['x', 'y'], 'series' => [3, 1]]), options: ['width' => 400, 'density' => 1]);
    $p = chartPixels($r);
    $all = implode('', $p['rows']);
    $x = substr_count($all, CHART_1);
    $y = substr_count($all, CHART_2);
    expect($x / ($x + $y))->toEqualWithDelta(0.75, 0.02);
    // The last quarter, from nine o'clock to twelve, is the second slice.
    $left = substr_count(implode('', array_map(static fn (string $row): string => substr($row, 0, 200 * 6), array_slice($p['rows'], 0, 150))), CHART_2);
    expect($left / $y)->toBeGreaterThan(0.8);
});

it('runs bars sideways, the first category at the bottom and the first series on top', function (): void {
    $r = ChartImage::render(chartNode(['kind' => 'bar', 'categories' => ['one', 'two'], 'series' => [['name' => 'A', 'data' => [10, 40]], ['name' => 'B', 'data' => [20, 30]]]]), options: ['density' => 1]);
    $lengths = static function (string $colour) use ($r): array {
        $out = [];
        foreach (chartPixels($r)['rows'] as $y => $row) {
            $n = substr_count($row, $colour);
            if ($n > 40 && ($out === [] || $y - end($out)[1] > 1 || abs(end($out)[0] - $n) > 1)) {
                $out[] = [$n, $y];
            } elseif ($n > 40) {
                $out[count($out) - 1][1] = $y;
            }
        }

        return $out;
    };
    $a = $lengths(CHART_1);
    $b = $lengths(CHART_2);
    expect($a)->toHaveCount(2)->and($b)->toHaveCount(2)
        ->and($a[0][0] / $a[1][0])->toEqualWithDelta(4.0, 0.1)
        ->and($a[0][1])->toBeLessThan($b[0][1])->and($a[1][1])->toBeLessThan($b[1][1]);
});

it('draws every kind it promises', function (array $node): void {
    expect(ChartImage::render($node)->reason)->toBeNull();
})->with([
    'line' => [chartNode(['kind' => 'line'])],
    'area, stacked and smooth' => [echartNode(['series' => [['type' => 'line', 'stack' => 's', 'areaStyle' => [], 'data' => [1, 2, 3]], ['type' => 'line', 'stack' => 's', 'smooth' => true, 'areaStyle' => ['opacity' => 0.3], 'data' => [3, 1, 2]]]])],
    'steps' => [echartNode(['series' => [['type' => 'line', 'step' => 'middle', 'data' => [1, 2, 3]]]])],
    'scatter' => [echartNode(['xAxis' => ['scale' => true], 'series' => [['type' => 'scatter', 'data' => [[1.5, 2], [3, 4]]]]])],
    'two value axes' => [echartNode(['yAxis' => [['name' => 'mm'], ['name' => 'C']], 'series' => [['type' => 'bar', 'data' => [1, 2, 3]], ['type' => 'line', 'yAxisIndex' => 1, 'data' => [100, 200, 300]]]])],
    'labels on the bars' => [echartNode(['series' => [['type' => 'bar', 'label' => ['show' => true, 'position' => 'top', 'formatter' => '{b}: {c}'], 'data' => [1, 2, 3]]]])],
    'a donut from rows' => [echartNode(['dataset' => ['source' => [['name' => 'x', 'n' => 1], ['name' => 'y', 'n' => 2]]], 'series' => [['type' => 'pie', 'radius' => ['40%', '70%'], 'encode' => ['itemName' => 'name', 'value' => 'n']]]])],
    'rows as lists with a header' => [echartNode(['xAxis' => ['type' => 'category'], 'dataset' => ['source' => [['month', 'a', 'b'], ['Jan', 1, 2], ['Feb', 3, 4]]], 'series' => [['type' => 'bar'], ['type' => 'bar']]])],
    'columns by name' => [echartNode(['xAxis' => ['type' => 'category'], 'dataset' => ['source' => ['month' => ['Jan', 'Feb'], 'a' => [1, 2]]], 'series' => ['type' => 'bar']])],
    'options with no effect on a still image' => [echartNode(['animation' => false, 'grid' => ['left' => 10], 'series' => [['type' => 'bar', 'barWidth' => '60%', 'emphasis' => ['focus' => 'series'], 'markLine' => [], 'data' => [1, 2, 3]]]])],
]);

it('refuses, by its path, anything it would otherwise leave out', function (array $node, string $says): void {
    $r = ChartImage::render($node);
    expect($r->reason)->toBe('unsupported')->and($r->message)->toContain($says)->and($r->png)->toBeNull();
})->with([
    'funnel' => [chartNode(['kind' => 'funnel']), 'funnel'],
    'heatmap' => [echartNode(['series' => [['type' => 'heatmap', 'data' => [[0, 0, 1]]]]]), 'heatmap'],
    'a mark line' => [echartNode(['series' => [['type' => 'bar', 'data' => [1], 'markLine' => ['data' => [['type' => 'average']]]]]]), '$.series[0].markLine'],
    'a visual map' => [echartNode(['visualMap' => ['min' => 0], 'series' => [['type' => 'bar', 'data' => [1]]]]), '$.visualMap'],
    'a zoom window' => [echartNode(['dataZoom' => [['start' => 50]], 'series' => [['type' => 'bar', 'data' => [1]]]]), '$.dataZoom'],
    'a hidden series' => [echartNode(['legend' => ['selected' => ['A' => false]], 'series' => [['type' => 'bar', 'name' => 'A', 'data' => [1]]]]), '$.legend.selected'],
    'a log axis' => [echartNode(['yAxis' => ['type' => 'log'], 'series' => [['type' => 'line', 'data' => [1]]]]), 'log'],
    'a time axis' => [echartNode(['xAxis' => ['type' => 'time'], 'series' => [['type' => 'line', 'data' => [['2030-01-01', 1]]]]]), 'time'],
    'a rose' => [echartNode(['series' => [['type' => 'pie', 'roseType' => 'area', 'data' => [['name' => 'x', 'value' => 1]]]]]), 'roseType'],
    'a pie with a negative slice' => [chartNode(['kind' => 'pie', 'series' => [1, -1, 2]]), 'below zero'],
    'a pie beside bars' => [echartNode(['series' => [['type' => 'pie', 'data' => [1]], ['type' => 'bar', 'data' => [1]]]]), 'pie'],
    'two titles' => [echartNode(['title' => [['text' => 'a'], ['text' => 'b']], 'series' => [['type' => 'bar', 'data' => [1]]]]), 'title'],
    'a transform' => [echartNode(['dataset' => [['source' => [['a' => 1]]], ['transform' => ['type' => 'sort']]], 'series' => [['type' => 'bar']]]), 'transform'],
    'a value past the axis' => [echartNode(['yAxis' => ['max' => 5], 'series' => [['type' => 'bar', 'data' => [1, 9]]]]), 'outside the max'],
    'two rows for one category' => [echartNode(['xAxis' => ['type' => 'category'], 'dataset' => ['source' => [['m' => 'Jan', 'v' => 1], ['m' => 'Jan', 'v' => 2]]], 'series' => [['type' => 'bar']]]), 'two values'],
    'a key nobody knows' => [echartNode(['series' => [['type' => 'bar', 'data' => [1], 'newIn2031' => true]]]), '$.series[0].newIn2031'],
    'a column placeholder' => [echartNode(['series' => [['type' => 'bar', 'data' => [1], 'label' => ['show' => true, 'formatter' => '{@v}']]]]), 'label.formatter'],
]);

it('refuses an option that breaks the page rules, and a node that is not a chart', function (): void {
    expect(ChartImage::render(echartNode(['series' => [['type' => 'bar', 'data' => [1], 'name' => '<b>']]]))->reason)->toBe('invalid')
        ->and(ChartImage::render(echartNode(['graphic' => ['x' => 1]]))->reason)->toBe('invalid')
        ->and(ChartImage::render(echartNode(['dataset' => ['source' => [['a' => 1]]], 'series' => [['type' => 'bar', 'encode' => ['y' => 'nope']]]]))->reason)->toBe('invalid')
        ->and(ChartImage::render(['type' => 'table', 'props' => []])->reason)->toBe('invalid');
});

it('says which character the font cannot draw, wherever it stands', function (array $node): void {
    $r = ChartImage::render($node);
    expect($r->reason)->toBe('text')->and($r->message)->toContain('U+4E2D');
})->with([
    'title' => [chartNode(['title' => "\u{4E2D}"])],
    'category' => [chartNode(['categories' => ['a', "\u{4E2D}", 'c']])],
    'series' => [chartNode(['series' => [['name' => "\u{4E2D}", 'data' => [1, 2, 3]]]])],
    'slice' => [chartNode(['kind' => 'pie', 'categories' => ['a', 'b', "\u{4E2D}"]])],
    'axis name' => [echartNode(['yAxis' => ['name' => "\u{4E2D}"], 'series' => [['type' => 'bar', 'data' => [1]]]])],
    'axis template' => [echartNode(['yAxis' => ['axisLabel' => ['formatter' => "{value} \u{4E2D}"]], 'series' => [['type' => 'bar', 'data' => [1]]]])],
]);

it('writes the currency code where the font has no sign for it', function (): void {
    expect(ChartImage::render(chartNode(['format' => 'currency', 'currency' => 'INR']))->reason)->toBeNull();
});

it('leaves the alternative text out rather than empty, and says so', function (): void {
    $r = ChartImage::render(chartNode(['title' => '']));
    expect($r->alt)->toBeNull()->and($r->notes)->toBe(['The node has neither a title nor a summary, so the image has no alternative text.'])->and($r->drawn())->toBeTrue();
});

it('uses the page\'s chart colours, and the caller\'s before those', function (): void {
    $node = chartNode(['series' => [['name' => 'A', 'data' => [1, 2, 3]], ['name' => 'B', 'data' => [3, 2, 1]]]]);
    $theme = ['color' => ['primary' => '#be123c'], 'chart' => ['teal' => 'oklch(0.623 0.214 259.815)']];
    $r = ChartImage::render($node, options: ['theme' => $theme]);
    expect(chartBars($r, 'be123c'))->toHaveCount(3)->and(chartBars($r, '2b7fff'))->toHaveCount(3);
    expect(ChartImage::render($node, options: ['theme' => json_decode(json_encode($theme))])->png)->toBe($r->png);
    expect(chartBars(ChartImage::render($node, options: ['theme' => $theme, 'colors' => ['#123456', 'rgb(1 2 3)']]), '123456'))->toHaveCount(3);

    $odd = ChartImage::render($node, options: ['theme' => ['color' => ['primary' => 'color-mix(in srgb, red, blue)']]]);
    expect($odd->notes)->toHaveCount(1)->and($odd->notes[0])->toContain('--cms-color-primary')->and(chartBars($odd, CHART_1))->toHaveCount(3);
});

it('reads bindings from the page data, inside an option too', function (): void {
    $node = echartNode(['xAxis' => ['type' => 'category'], 'dataset' => ['source' => ['$bind' => 'report.rows']], 'series' => [['type' => 'bar']]], ['title' => ['$bind' => 'report.name']]);
    $r = ChartImage::render($node, ['report' => ['name' => 'From data', 'rows' => [['m' => 'Jan', 'v' => 1], ['m' => 'Feb', 'v' => 2]]]]);
    expect($r->alt)->toBe('From data')->and(chartBars($r, CHART_1))->toHaveCount(2)
        ->and(ChartImage::render($node)->reason)->toBe('empty');
});

it('stops at each limit, before the image takes memory', function (array $options, string $reason): void {
    $node = chartNode(['categories' => array_map(strval(...), range(1, 200)), 'series' => range(1, 200)]);
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $r = ChartImage::render($node, options: $options);
    expect($r->reason)->toBe($reason)->and($r->drawn())->toBeFalse();
    if ($reason !== 'too_slow') {
        expect(memory_get_peak_usage() - $before)->toBeLessThan(2_000_000);
    }
})->with([
    'points' => [['limits' => ['points' => 199]], 'too_many_points'],
    'pixels, by size' => [['width' => 100_000], 'too_many_pixels'],
    'pixels, by density' => [['density' => 100], 'too_many_pixels'],
    'pixels, lowered' => [['limits' => ['pixels' => 1000]], 'too_many_pixels'],
    'memory' => [['limits' => ['bytes' => 100_000]], 'too_much_memory'],
    'text' => [['limits' => ['text' => 3]], 'text'],
    'time' => [['limits' => ['seconds' => 0.0001]], 'too_slow'],
]);

it('raises a limit when the app asks', function (): void {
    $node = chartNode(['kind' => 'line', 'categories' => array_map(strval(...), range(1, 6000)), 'series' => range(1, 6000)]);
    expect(ChartImage::render($node)->reason)->toBe('too_many_points')
        ->and(ChartImage::render($node, options: ['limits' => ['points' => 6000]])->reason)->toBeNull();
});

it('says a chart does not fit instead of drawing it over itself', function (): void {
    expect(ChartImage::render(chartNode([]), options: ['width' => 60])->reason)->toBe('too_small')
        ->and(ChartImage::render(chartNode([]), options: ['height' => 60])->reason)->toBe('too_small')
        ->and(ChartImage::render(chartNode(['kind' => 'bar', 'categories' => array_map(strval(...), range(1, 100)), 'series' => range(1, 100)]))->reason)->toBe('too_small');
});

it('says when labels are shortened or left out', function (): void {
    $long = ChartImage::render(chartNode(['categories' => [str_repeat('a very long name ', 20), 'b', 'c']]));
    expect($long->notes)->toBe(['Some labels are shortened to fit.']);
    $many = ChartImage::render(chartNode(['kind' => 'line', 'categories' => array_map(static fn (int $i): string => 'Day '.$i, range(1, 120)), 'series' => range(1, 120)]));
    expect($many->notes)->toHaveCount(1)->and($many->notes[0])->toContain('of its 120 categories');
});

it('refuses options it does not know', function (array $options): void {
    expect(fn () => ChartImage::render(chartNode([]), options: $options))->toThrow(InvalidArgumentException::class);
})->with([
    [['widht' => 5]], [['width' => 0]], [['width' => '640']], [['density' => -1]], [['background' => 'nope']], [['background' => '#00000080']],
    [['colors' => []]], [['colors' => ['nope']]], [['limits' => ['pixel' => 1]]], [['limits' => ['pixels' => 0]]], [['labels' => ['other' => 'x']]],
]);

it('turns the title off, and draws on a dark background when asked', function (): void {
    $with = ChartImage::render(chartNode([]));
    $without = ChartImage::render(chartNode([]), options: ['title' => false]);
    expect(chartBars($without, CHART_1)[1][1])->toBeLessThan(chartBars($with, CHART_1)[1][1])->and($without->alt)->toBe('A chart');
    $dark = chartPixels(ChartImage::render(chartNode([]), options: ['background' => '#0b1220', 'color' => '#e2e8f0']));
    expect(substr($dark['rows'][0], 0, 6))->toBe('0b1220');
});

it('needs fine-print, and says so without it', function (): void {
    $code = 'spl_autoload_register(function ($c) { if (str_starts_with($c, "FancyCms")) { require $argv[1] ?? $GLOBALS["argv"][1]."/".str_replace(["FancyCms", chr(92)], ["", "/"], $c).".php"; } });'
        .'$r = FancyCms\Charts\ChartImage::render(["type" => "chart", "props" => ["title" => "T"]]); echo $r->reason, "|", $r->alt;';
    $code = str_replace('$argv[1] ?? ', '', $code);
    $process = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__).'/src'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    expect(proc_close($process))->toBe(0)->and($out)->toBe('missing_package|T');
});

it('reads the colours a theme is written in', function (string $css, ?array $is): void {
    expect(CssColour::parse($css, ['--a' => '#0f0', '--b' => 'var(--a)', '--loop' => 'var(--loop)']))->toBe($is);
})->with([
    ['#FFF', ['#ffffff', 1.0]], ['#11223380', ['#112233', 128 / 255]], ['rgb(255, 0, 10)', ['#ff000a', 1.0]], ['rgba(0 0 0 / 50%)', ['#000000', 0.5]],
    ['hsl(120 100% 25%)', ['#008000', 1.0]], ['hsl(0.5turn, 100%, 50%)', ['#00ffff', 1.0]], ['oklch(1 0 0)', ['#ffffff', 1.0]], ['Tomato', ['#ff6347', 1.0]],
    ['var(--b)', ['#00ff00', 1.0]], ['var(--none, #123456)', ['#123456', 1.0]], ['var(--loop)', null], ['var(--none)', null],
    ['color-mix(in srgb, red, blue)', null], ['#12345', null], ['url(x)', null], ['', null],
]);
