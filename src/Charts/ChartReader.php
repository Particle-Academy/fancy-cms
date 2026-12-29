<?php

declare(strict_types=1);

namespace FancyCms\Charts;

use Closure;
use FancyCms\Render\EchartOption;
use FancyCms\Render\Infographics;
use FancyCms\Render\JsValue;
use FancyCms\Render\NumberFormat;
use FinePrint\Render\Drawing;
use stdClass;

/**
 * Reads a `chart` or an `echart` node's resolved props into a {@see ChartModel}.
 *
 * The rule for an `echart` option: every key is either READ here, on a short
 * list of keys that change nothing in a still image (tooltips, animation,
 * hover states, spacing), or REFUSED by its path. A key added to ECharts, or
 * one nobody thought of, is therefore refused rather than ignored: an image
 * must not lack part of a chart without saying so.
 *
 * @internal
 */
final class ChartReader
{
    /** Keys that change nothing in a still image, or only its look, on any object. */
    private const COSMETIC = [
        'id', 'animation', 'animationDuration', 'animationEasing', 'animationDelay', 'animationThreshold', 'animationDurationUpdate',
        'animationEasingUpdate', 'animationDelayUpdate', 'tooltip', 'emphasis', 'blur', 'select', 'selectedMode', 'silent', 'triggerEvent',
        'z', 'zlevel', 'cursor', 'universalTransition', 'legendHoverLink', 'hoverLayerThreshold',
    ];

    private const AXIS_COSMETIC = [
        'axisLine', 'axisTick', 'minorTick', 'splitLine', 'minorSplitLine', 'splitArea', 'axisPointer', 'nameLocation', 'nameTextStyle',
        'nameGap', 'nameRotate', 'nameTruncate', 'offset', 'splitNumber', 'minInterval', 'maxInterval', 'interval', 'alignTicks', 'position',
        'startValue', 'deduplication',
    ];

    private const SERIES_COSMETIC = [
        'barWidth', 'barMaxWidth', 'barMinWidth', 'barMinHeight', 'barGap', 'barCategoryGap', 'showBackground', 'backgroundStyle', 'roundCap',
        'clip', 'large', 'largeThreshold', 'progressive', 'progressiveThreshold', 'progressiveChunkMode', 'sampling', 'symbolRotate',
        'symbolKeepAspect', 'symbolOffset', 'showAllSymbol', 'smoothMonotone', 'labelLayout', 'realtimeSort',
        'center', 'left', 'right', 'top', 'bottom', 'width', 'height', 'avoidLabelOverlap', 'labelLine', 'percentPrecision', 'minAngle',
        'minShowLabelAngle', 'padAngle', 'selectedOffset', 'stillShowZeroSum', 'hoverAnimation', 'hoverOffset',
        'legendIcon', 'seriesLayoutBy', 'dimensions',
    ];

    private ChartModel $model;

    /** @var array<string,array{0:string,1:float}> name => palette colour */
    private array $named = [];

    private int $used = 0;

    /**
     * @param  list<array{0:string,1:float}>  $palette
     * @param  array<string,string>  $variables  the page's CSS variables, for `var()` in an option
     */
    private function __construct(private array $palette, private readonly array $variables, private readonly int $maxPoints)
    {
        $this->model = new ChartModel;
    }

    /**
     * @param  array<string,mixed>  $props  resolved
     * @param  list<array{0:string,1:float}>  $palette
     * @param  array<string,string>  $variables
     *
     * @throws CannotDraw
     */
    public static function read(string $type, array $props, array $palette, array $variables, int $maxPoints): ChartModel
    {
        $reader = new self($palette, $variables, $maxPoints);
        $type === 'chart' ? $reader->chart($props) : $reader->echart($props);

        return $reader->model;
    }

    // ── the `chart` node ─────────────────────────────────────────────────────

    /** @param array<string,mixed> $props */
    private function chart(array $props): void
    {
        $m = $this->model;
        $data = Infographics::chartData($props);
        if ($data === null) {
            throw new CannotDraw('empty', 'The chart has no data.');
        }
        ['kind' => $kind, 'categories' => $categories, 'series' => $series, 'spec' => $spec] = $data;
        $this->budget(count($categories) * count($series));
        if ($kind === 'funnel') {
            throw new CannotDraw('unsupported', 'A funnel chart cannot be drawn as an image.');
        }
        $format = self::numbers($spec);
        if ($kind === 'pie') {
            $slices = [];
            foreach ($categories as $i => $name) {
                $slices[] = [$name, $series[0]['values'][$i] ?? null, null];
            }
            $m->legend = 'bottom';
            $this->pie($slices, 0.4, 0.7, 90.0, true, static fn (float $v, string $name, float $share): string => $name);

            return;
        }
        $m->categories = $categories;
        $m->horizontal = $kind === 'bar';
        $m->axes = [ChartModel::axis($format)];
        $m->legend = count($series) > 1 ? 'bottom' : null;
        foreach ($series as $s) {
            $points = [];
            foreach ($categories as $i => $_) {
                $points[] = [(float) $i, $s['values'][$i] ?? null, null];
            }
            $colour = $this->next($s['name']);
            $m->series[] = self::seriesOf($kind === 'line' ? 'line' : 'bar', $s['name'], $points, $colour);
        }
        $this->finish();
    }

    /** @param array{format:string,currency:string,decimals:?int} $spec */
    private static function numbers(array $spec): Closure
    {
        return static function (float $v, ?float $step = null) use ($spec): string {
            $text = NumberFormat::format($v, $spec);
            // A currency sign the bundled font lacks (the rupee's) becomes its code, as for a currency with no sign.
            foreach ($spec['format'] === 'currency' ? Drawing::undrawable($text) : [] as $sign) {
                $text = str_replace($sign, $spec['currency'].' ', $text);
            }

            return $text;
        };
    }

    // ── the `echart` node ────────────────────────────────────────────────────

    /** @param array<string,mixed> $props */
    private function echart(array $props): void
    {
        $m = $this->model;
        if (! array_key_exists('option', $props) || $props['option'] === null || $props['option'] === []) {
            throw new CannotDraw('empty', 'The chart has no option.');
        }
        $errors = EchartOption::errors($props['option'], bindings: false);
        if ($errors !== []) {
            throw new CannotDraw('invalid', 'The chart option breaks a rule at '.$errors[0].'.');
        }
        $o = self::arrays($props['option']);
        $this->only($o, '$', ['title', 'legend', 'xAxis', 'yAxis', 'dataset', 'series', 'color'], [
            'grid', 'tooltip', 'axisPointer', 'backgroundColor', 'textStyle', 'darkMode', 'useUTC',
        ]);

        $title = self::first($o['title'] ?? null, 'title');
        if (($title['show'] ?? true) !== false) {
            $m->title = JsValue::text($title['text'] ?? null);
            $m->subtitle = JsValue::text($title['subtext'] ?? null);
        }
        if (isset($o['color'])) {
            $colours = array_values(array_filter(array_map(fn (mixed $c): ?array => $this->colour($c, '$.color'), is_array($o['color']) ? $o['color'] : [$o['color']])));
            $this->palette = $colours !== [] ? $colours : $this->palette;
        }
        $this->legend($o);

        $series = $o['series'] ?? [];
        $series = is_array($series) && ! array_is_list($series) ? [$series] : $series;
        if (! is_array($series) || $series === []) {
            throw new CannotDraw('empty', 'The chart has no series.');
        }
        $types = array_values(array_unique(array_map(static fn (mixed $s): string => is_array($s) && is_string($s['type'] ?? null) ? $s['type'] : '', $series)));
        foreach ($types as $type) {
            if (! in_array($type, ['line', 'bar', 'pie', 'scatter', 'effectScatter'], true)) {
                throw new CannotDraw('unsupported', 'A "'.$type.'" series cannot be drawn as an image.');
            }
        }
        $tables = $this->tables($o['dataset'] ?? null);
        if (in_array('pie', $types, true)) {
            if (count($series) > 1) {
                throw new CannotDraw('unsupported', 'A pie together with another series cannot be drawn as an image.');
            }
            $this->pieSeries($series[0], $tables);

            return;
        }
        $this->cartesian($o, $series, $tables);
    }

    /** @param array<string,mixed> $o */
    private function legend(array $o): void
    {
        if (! array_key_exists('legend', $o) || $o['legend'] === null) {
            return;
        }
        $legend = self::first($o['legend'], 'legend');
        $this->only($legend, '$.legend', ['show', 'data', 'bottom', 'top'], [
            'type', 'left', 'right', 'width', 'height', 'orient', 'align', 'padding', 'itemGap', 'itemWidth', 'itemHeight', 'itemStyle', 'lineStyle',
            'symbolRotate', 'inactiveColor', 'inactiveBorderColor', 'inactiveBorderWidth', 'textStyle', 'icon', 'backgroundColor', 'borderColor',
            'borderWidth', 'borderRadius', 'pageButtonItemGap', 'pageButtonGap', 'pageButtonPosition', 'pageFormatter', 'pageIconColor',
            'pageIconInactiveColor', 'pageIconSize', 'pageTextStyle', 'scrollDataIndex', 'selector',
        ]);
        if (($legend['show'] ?? true) === false) {
            return;
        }
        // Below the chart unless the option puts it at the top, as ECharts 6 does.
        $this->model->legend = isset($legend['top']) && $legend['top'] !== 'bottom' ? 'top' : 'bottom';
        if (is_array($legend['data'] ?? null) && $legend['data'] !== []) {
            $this->model->legendNames = array_values(array_map(static fn (mixed $d): string => JsValue::text(is_array($d) ? ($d['name'] ?? null) : $d), $legend['data']));
        }
    }

    // ── datasets ─────────────────────────────────────────────────────────────

    /** @return list<array{dims:list<string>,rows:list<list<mixed>>}> */
    private function tables(mixed $dataset): array
    {
        if ($dataset === null || $dataset === []) {
            return [];
        }
        $out = [];
        foreach (is_array($dataset) && array_is_list($dataset) ? $dataset : [$dataset] as $i => $d) {
            $at = '$.dataset'.(array_is_list((array) $dataset) ? '['.$i.']' : '');
            $d = is_array($d) ? $d : [];
            $this->only($d, $at, ['source', 'dimensions', 'sourceHeader'], ['id']);
            $out[] = $this->table($d, $at);
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $d
     * @return array{dims:list<string>,rows:list<list<mixed>>}
     */
    private function table(array $d, string $at): array
    {
        $source = $d['source'] ?? [];
        $given = [];
        foreach (is_array($d['dimensions'] ?? null) ? $d['dimensions'] : [] as $dimension) {
            $given[] = JsValue::text(is_array($dimension) ? ($dimension['name'] ?? null) : $dimension);
        }
        if (! is_array($source) || $source === []) {
            return ['dims' => $given, 'rows' => []];
        }
        $rows = [];
        if (! array_is_list($source)) {
            // Columns by name.
            $dims = $given !== [] ? $given : array_map(strval(...), array_keys($source));
            $length = max(array_map(static fn (mixed $c): int => is_array($c) ? count($c) : 0, $source) ?: [0]);
            $this->budget($length * count($dims));
            for ($i = 0; $i < $length; $i++) {
                $rows[] = array_map(static fn (string $k): mixed => is_array($source[$k] ?? null) ? ($source[$k][$i] ?? null) : null, $dims);
            }

            return ['dims' => $dims, 'rows' => $rows];
        }
        $this->budget(count($source));
        $first = $source[0];
        if (is_array($first) && ! array_is_list($first) || $first === []) {
            // One object a row. Its first row names the columns, as in ECharts; a column a later row adds comes after them.
            $dims = $given;
            if ($dims === []) {
                $seen = [];
                foreach ($source as $row) {
                    foreach (is_array($row) && ! array_is_list($row) ? $row : [] as $key => $_) {
                        $seen[$key] = true;
                    }
                }
                $dims = array_map(strval(...), array_keys($seen));
            }
            $this->budget(count($source) * max(1, count($dims)));
            foreach ($source as $row) {
                $rows[] = array_map(static fn (string $k): mixed => is_array($row) ? ($row[$k] ?? null) : null, $dims);
            }
        } elseif (is_array($first)) {
            $header = $d['sourceHeader'] ?? null;
            if ($header === null || $header === 'auto') {
                $header = $given === [];
                foreach (array_slice($first, 0, 10) as $cell) {
                    $header = $header && ($cell === null || is_string($cell));
                }
            }
            $skip = is_int($header) ? max(0, $header) : ($header === true ? 1 : 0);
            $dims = $given !== [] ? $given : array_map(static fn (mixed $c, int $i): string => $skip > 0 ? JsValue::text($c) : (string) $i, $first, array_keys($first));
            $this->budget(count($source) * max(1, count($dims)));
            foreach (array_slice($source, $skip) as $row) {
                $rows[] = is_array($row) ? array_values($row) : [];
            }
        } else {
            // A plain list of values: one column.
            $dims = $given !== [] ? $given : ['value'];
            $rows = array_map(static fn (mixed $v): array => [$v], $source);
        }
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                if (is_array($cell)) {
                    throw new CannotDraw('unsupported', 'A row in '.$at.'.source holds a list or an object where a value belongs.');
                }
            }
        }

        return ['dims' => $dims, 'rows' => $rows];
    }

    /**
     * Which column a series reads for a role, by its `encode`, or null when it does not say.
     *
     * @param  array<string,mixed>  $s
     * @param  array{dims:list<string>,rows:list<list<mixed>>}  $table
     */
    private function column(array $s, array $table, string $role, string $at): ?int
    {
        $encode = is_array($s['encode'] ?? null) ? $s['encode'] : [];
        $value = $encode[$role] ?? null;
        if (is_array($value)) {
            if (count($value) > 1) {
                throw new CannotDraw('unsupported', $at.'.encode.'.$role.' reads more than one column.');
            }
            $value = $value[0] ?? null;
        }
        if ($value === null) {
            return null;
        }
        if (is_int($value) && ! in_array((string) $value, $table['dims'], true)) {
            $index = $value >= 0 && $value < count($table['dims']) ? $value : false;
        } else {
            $index = array_search(JsValue::text($value), $table['dims'], true);
        }
        if ($index === false) {
            throw new CannotDraw('invalid', $at.'.encode.'.$role.' names a column that is not in the rows.');
        }

        return $index;
    }

    /**
     * @param  array<string,mixed>  $s
     * @param  list<array{dims:list<string>,rows:list<list<mixed>>}>  $tables
     * @return ?array{dims:list<string>,rows:list<list<mixed>>}
     */
    private function tableOf(array $s, array $tables, string $at): ?array
    {
        if (array_key_exists('data', $s) && $s['data'] !== null) {
            return null;
        }
        if (($s['seriesLayoutBy'] ?? 'column') !== 'column') {
            throw new CannotDraw('unsupported', $at.'.seriesLayoutBy reads the dataset by row.');
        }
        $index = $s['datasetIndex'] ?? 0;
        $table = is_int($index) ? ($tables[$index] ?? null) : null;
        if ($table === null && $tables !== []) {
            throw new CannotDraw('invalid', $at.'.datasetIndex names a dataset that is not there.');
        }

        return $table ?? ['dims' => [], 'rows' => []];
    }

    // ── pie ──────────────────────────────────────────────────────────────────

    /** @param list<array{dims:list<string>,rows:list<list<mixed>>}> $tables */
    private function pieSeries(array $s, array $tables): void
    {
        $at = '$.series[0]';
        $this->only($s, $at, ['type', 'name', 'data', 'encode', 'datasetIndex', 'radius', 'startAngle', 'endAngle', 'clockwise', 'roseType', 'label', 'itemStyle', 'color', 'colorBy'], self::SERIES_COSMETIC);
        if (! in_array($s['roseType'] ?? false, [false, null], true)) {
            throw new CannotDraw('unsupported', $at.'.roseType cannot be drawn as an image.');
        }
        if (($s['endAngle'] ?? 'auto') !== 'auto') {
            throw new CannotDraw('unsupported', $at.'.endAngle cannot be drawn as an image.');
        }
        $slices = [];
        $table = $this->tableOf($s, $tables, $at);
        if ($table !== null) {
            $name = $this->column($s, $table, 'itemName', $at) ?? 0;
            $value = $this->column($s, $table, 'value', $at) ?? (count($table['dims']) > 1 ? 1 : 0);
            foreach ($table['rows'] as $row) {
                $slices[] = [JsValue::text($row[$name] ?? null), self::value($row[$value] ?? null), null];
            }
        } else {
            $data = is_array($s['data']) && array_is_list($s['data']) ? $s['data'] : [];
            $this->budget(count($data));
            foreach ($data as $i => $item) {
                $own = $this->item($item, $at.'.data['.$i.']');
                $slices[] = [$own['name'], self::value($own['value']), $own['colour']];
            }
        }
        $radius = $s['radius'] ?? [0, '75%'];
        [$inner, $outer] = is_array($radius) ? [$radius[0] ?? 0, $radius[1] ?? '75%'] : [0, $radius];
        $outer = max(0.1, min(1.0, self::fraction($outer, 0.75)));
        $label = is_array($s['label'] ?? null) ? $s['label'] : [];
        $format = null;
        if (($label['show'] ?? true) !== false && ($label['position'] ?? 'outside') !== 'center') {
            $template = $this->template($label['formatter'] ?? '{b}', $at.'.label.formatter');
            $series = JsValue::text($s['name'] ?? null);
            $format = static fn (float $v, string $name, float $share): string => strtr($template, ['{a}' => $series, '{b}' => $name, '{c}' => JsValue::string($v), '{d}' => JsValue::string(round($share * 100, 2))]);
        } elseif (($label['position'] ?? null) === 'center' && ($label['show'] ?? true) !== false) {
            throw new CannotDraw('unsupported', $at.'.label.position "center" cannot be drawn as an image.');
        }
        $start = $s['startAngle'] ?? 90;
        $this->pie($slices, min($outer * 0.95, self::fraction($inner, 0.0)), $outer, is_int($start) || is_float($start) ? (float) $start : 90.0, ($s['clockwise'] ?? true) !== false, $format);
    }

    /** @param list<array{0:string,1:?float,2:?array{0:string,1:float}}> $slices */
    private function pie(array $slices, float $inner, float $outer, float $start, bool $clockwise, ?Closure $label): void
    {
        $m = $this->model;
        $drawn = [];
        $sum = 0.0;
        foreach ($slices as [$name, $value, $colour]) {
            // Every slice takes its place in the palette, so a gap does not change its neighbours' colours.
            $colour ??= $this->next($name);
            if ($value === null) {
                $m->missing++;
                $m->incomplete = true;

                continue;
            }
            if ($value < 0) {
                throw new CannotDraw('unsupported', 'A pie cannot show a value below zero.');
            }
            $sum += $value;
            $drawn[] = ['name' => $name, 'value' => $value, 'colour' => $colour];
        }
        if ($drawn === [] || $sum <= 0.0) {
            throw new CannotDraw('empty', $drawn === [] ? 'The chart has no values.' : 'Every value of the pie is zero.');
        }
        $m->pie = ['inner' => $inner, 'outer' => $outer, 'start' => $start, 'clockwise' => $clockwise, 'label' => $label, 'slices' => $drawn];
    }

    // ── charts with axes ─────────────────────────────────────────────────────

    /**
     * @param  array<string,mixed>  $o
     * @param  list<mixed>  $series
     * @param  list<array{dims:list<string>,rows:list<list<mixed>>}>  $tables
     */
    private function cartesian(array $o, array $series, array $tables): void
    {
        $m = $this->model;
        $x = $this->axes($o['xAxis'] ?? [], '$.xAxis');
        $y = $this->axes($o['yAxis'] ?? [], '$.yAxis');
        $m->horizontal = $y[0]['type'] === 'category' && $x[0]['type'] !== 'category';
        [$base, $values, $baseAt, $valueAt] = $m->horizontal ? [$y, $x, '$.yAxis', '$.xAxis'] : [$x, $y, '$.xAxis', '$.yAxis'];
        if (count($base) > 1) {
            throw new CannotDraw('unsupported', $baseAt.' has more than one axis.');
        }
        if (count($values) > 2) {
            throw new CannotDraw('unsupported', $valueAt.' has more than two axes.');
        }
        foreach ($values as $i => $axis) {
            if ($axis['type'] === 'category') {
                throw new CannotDraw('unsupported', 'A chart whose two axes are both categories cannot be drawn as an image.');
            }
            if ($axis['inverse']) {
                throw new CannotDraw('unsupported', $valueAt.(count($values) > 1 ? '['.$i.']' : '').'.inverse cannot be drawn on an axis of values.');
            }
            $m->axes[] = $axis['axis'];
        }
        $category = $base[0]['type'] === 'category';
        $m->baseName = $base[0]['axis']['name'];
        $m->baseShow = $base[0]['axis']['show'];
        $m->baseInverse = $base[0]['inverse'];
        $m->edgeToEdge = $base[0]['edge'];
        if (! $category) {
            if ($m->baseInverse) {
                throw new CannotDraw('unsupported', $baseAt.'.inverse cannot be drawn on an axis of values.');
            }
            $m->baseAxis = $base[0]['axis'];
        }

        $collect = $category && $base[0]['data'] === null;
        /** @var array<string,int> $index */
        $index = [];
        $names = $base[0]['data'] ?? [];
        foreach ($names as $i => $name) {
            $index[$name] ??= $i;
        }
        $place = static function (mixed $v) use (&$names, &$index, $collect): ?float {
            if (! $collect && (is_int($v) || is_float($v))) {
                return $v >= 0 && $v < count($names) ? (float) $v : null;
            }
            $name = JsValue::text($v);
            if (! isset($index[$name])) {
                if (! $collect) {
                    return null;
                }
                $index[$name] = count($names);
                $names[] = $name;
            }

            return (float) $index[$name];
        };

        $free = 0;
        foreach ($series as $i => $s) {
            $at = '$.series['.$i.']';
            $s = is_array($s) ? $s : [];
            $this->only($s, $at, [
                'type', 'name', 'data', 'encode', 'datasetIndex', 'xAxisIndex', 'yAxisIndex', 'coordinateSystem', 'stack', 'stackStrategy', 'colorBy', 'color',
                'itemStyle', 'lineStyle', 'areaStyle', 'label', 'endLabel', 'connectNulls', 'smooth', 'step', 'symbol', 'symbolSize', 'showSymbol',
            ], self::SERIES_COSMETIC);
            if (($s['coordinateSystem'] ?? 'cartesian2d') !== 'cartesian2d') {
                throw new CannotDraw('unsupported', $at.'.coordinateSystem cannot be drawn as an image.');
            }
            if (! in_array($s['stackStrategy'] ?? 'samesign', ['samesign'], true)) {
                throw new CannotDraw('unsupported', $at.'.stackStrategy cannot be drawn as an image.');
            }
            if (is_array($s['endLabel'] ?? null) && ($s['endLabel']['show'] ?? false) === true) {
                throw new CannotDraw('unsupported', $at.'.endLabel cannot be drawn as an image.');
            }
            $type = $s['type'] === 'effectScatter' ? 'scatter' : $s['type'];
            if ($type === 'bar' && ! $category) {
                throw new CannotDraw('unsupported', $at.' is a bar series, and neither axis has categories.');
            }
            [$baseKey, $valueKey, $valueIndex] = $m->horizontal ? ['y', 'x', 'xAxisIndex'] : ['x', 'y', 'yAxisIndex'];
            $name = JsValue::text($s['name'] ?? null);
            $read = [];
            $table = $this->tableOf($s, $tables, $at);
            if ($table !== null) {
                if ($table['rows'] === []) {
                    $table['dims'] = [];
                    $from = $to = 0;
                } elseif ($category) {
                    $from = $this->column($s, $table, $baseKey, $at) ?? 0;
                    $to = $this->column($s, $table, $valueKey, $at) ?? min(1 + $free, max(0, count($table['dims']) - 1));
                    $free++;
                } else {
                    $from = $this->column($s, $table, $baseKey, $at) ?? $free;
                    $to = $this->column($s, $table, $valueKey, $at) ?? $free + 1;
                    $free += 2;
                }
                $name = $name !== '' ? $name : ($table['dims'][$to] ?? '');
                foreach ($table['rows'] as $row) {
                    $read[] = [$row[$from] ?? null, $row[$to] ?? null, null];
                }
            } else {
                $data = is_array($s['data']) && array_is_list($s['data']) ? $s['data'] : [];
                $this->budget(count($data));
                foreach ($data as $n => $item) {
                    $own = $this->item($item, $at.'.data['.$n.']');
                    $v = $own['value'];
                    if (is_array($v)) {
                        $pair = $m->horizontal ? [$v[1] ?? null, $v[0] ?? null] : [$v[0] ?? null, $v[1] ?? null];
                        $read[] = [$pair[0], $pair[1], $own['colour']];
                    } elseif (! $category) {
                        $read[] = [$n, $v, $own['colour']];
                    } else {
                        // One value a category, by position.
                        $read[] = [$collect ? (string) $n : $n, $v, $own['colour']];
                    }
                }
            }

            $points = [];
            $taken = [];
            foreach ($read as [$where, $v, $colour]) {
                if (is_array($where) || is_array($v)) {
                    throw new CannotDraw('unsupported', $at.' holds a list where a value belongs.');
                }
                $v = self::value($v);
                if ($category) {
                    $position = $place($where);
                    if ($position === null) {
                        if ($v === null) {
                            continue;
                        }
                        throw new CannotDraw('invalid', $at.' has a value for a category the axis does not list.');
                    }
                    if ($type !== 'scatter') {
                        if (isset($taken[(int) $position])) {
                            throw new CannotDraw('unsupported', $at.' has two values for one category.');
                        }
                        $taken[(int) $position] = true;
                    }
                } else {
                    $position = self::value($where);
                    if ($position === null) {
                        $m->missing++;

                        continue;
                    }
                }
                $points[] = [$position, $v, $colour];
            }
            $axisIndex = $s[$valueIndex] ?? 0;
            if (! is_int($axisIndex) || ! isset($m->axes[$axisIndex])) {
                throw new CannotDraw('invalid', $at.'.'.$valueIndex.' names an axis that is not there.');
            }
            $m->series[] = $this->style($s, $type, $name, $points, $axisIndex, $at);
        }
        if ($category) {
            $m->categories = $names;
        }
        $this->finish();
    }

    /**
     * @return list<array{type:string,data:?list<string>,inverse:bool,edge:bool,axis:array<string,mixed>}>
     */
    private function axes(mixed $raw, string $at): array
    {
        $list = is_array($raw) && array_is_list($raw) && $raw !== [] ? $raw : [$raw];
        $out = [];
        foreach ($list as $i => $a) {
            $here = $at.(count($list) > 1 ? '['.$i.']' : '');
            $a = is_array($a) ? $a : [];
            $this->only($a, $here, ['type', 'data', 'name', 'min', 'max', 'inverse', 'show', 'axisLabel', 'scale', 'boundaryGap', 'gridIndex'], self::AXIS_COSMETIC);
            $type = $a['type'] ?? (is_array($a['data'] ?? null) ? 'category' : 'value');
            if ($type !== 'category' && $type !== 'value') {
                throw new CannotDraw('unsupported', $here.'.type "'.JsValue::text($type).'" cannot be drawn as an image.');
            }
            if (! in_array($a['gridIndex'] ?? 0, [0], true)) {
                throw new CannotDraw('unsupported', $here.'.gridIndex: only one grid can be drawn as an image.');
            }
            $label = is_array($a['axisLabel'] ?? null) ? $a['axisLabel'] : [];
            $template = isset($label['formatter']) ? $this->template($label['formatter'], $here.'.axisLabel.formatter') : null;
            $data = null;
            if ($type === 'category' && is_array($a['data'] ?? null)) {
                $data = array_values(array_map(static fn (mixed $c): string => JsValue::text(is_array($c) ? ($c['value'] ?? null) : $c), $a['data']));
                $this->budget(count($data));
                if ($template !== null) {
                    $data = array_map(static fn (string $c): string => strtr($template, ['{value}' => $c]), $data);
                }
            } elseif ($type === 'category' && $template !== null && $template !== '{value}') {
                throw new CannotDraw('unsupported', $here.'.axisLabel.formatter needs the axis to list its categories.');
            }
            $limits = [];
            foreach (['min', 'max'] as $end) {
                $v = $type === 'value' ? ($a[$end] ?? null) : null;
                if ($type === 'category' && ($a[$end] ?? null) !== null) {
                    throw new CannotDraw('unsupported', $here.'.'.$end.' cannot be drawn on an axis of categories.');
                }
                if (is_string($v) && in_array($v, ['dataMin', 'dataMax'], true)) {
                    throw new CannotDraw('unsupported', $here.'.'.$end.' "'.$v.'" cannot be drawn as an image.');
                }
                $limits[$end] = self::value($v);
            }
            $out[] = [
                'type' => $type,
                'data' => $data,
                'inverse' => ($a['inverse'] ?? false) === true,
                'edge' => ($a['boundaryGap'] ?? true) === false,
                'axis' => ChartModel::axis(self::plain($template), JsValue::text($a['name'] ?? null), $limits['min'], $limits['max'], ($a['scale'] ?? false) === true, ($a['show'] ?? true) !== false && ($label['show'] ?? true) !== false),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $s
     * @param  list<array{0:float,1:?float,2:?array{0:string,1:float}}>  $points
     * @return array<string,mixed>
     */
    private function style(array $s, string $type, string $name, array $points, int $axis, string $at): array
    {
        $item = is_array($s['itemStyle'] ?? null) ? $s['itemStyle'] : [];
        $line = is_array($s['lineStyle'] ?? null) ? $s['lineStyle'] : [];
        $own = $this->own($item['color'] ?? $s['color'] ?? null, $at.'.itemStyle.color') ?? null;
        $colour = $own ?? $this->next($name !== '' ? $name : $at);
        $colour = [$colour[0], $colour[1] * self::opacity($item['opacity'] ?? null)];
        if (($s['colorBy'] ?? null) === 'data' && $own === null) {
            foreach ($points as $i => $p) {
                $points[$i][2] ??= $this->palette[$i % count($this->palette)];
            }
        }
        $lineColour = $this->own($line['color'] ?? null, $at.'.lineStyle.color') ?? $colour;
        $out = self::seriesOf($type, $name, $points, $colour);
        $out['axis'] = $axis;
        $out['stack'] = ($s['stack'] ?? null) !== null && $s['stack'] !== '' && $type !== 'scatter' ? JsValue::text($s['stack']) : null;
        $out['lineColour'] = [$lineColour[0], $lineColour[1] * self::opacity($line['opacity'] ?? null)];
        $width = $line['width'] ?? 2;
        $out['width'] = is_int($width) || is_float($width) ? max(0.0, min(20.0, (float) $width)) : 2.0;
        $out['dash'] = match ($line['type'] ?? 'solid') {
            'dashed' => [6.0, 4.0],
            'dotted' => [2.0, 3.0],
            default => [],
        };
        if ($type === 'line' && array_key_exists('areaStyle', $s) && $s['areaStyle'] !== null) {
            $area = is_array($s['areaStyle']) ? $s['areaStyle'] : [];
            $fill = $this->own($area['color'] ?? null, $at.'.areaStyle.color') ?? $colour;
            $out['area'] = [$fill[0], $fill[1] * self::opacity($area['opacity'] ?? 0.7)];
        }
        $smooth = $s['smooth'] ?? false;
        $out['smooth'] = $smooth === true || ((is_int($smooth) || is_float($smooth)) && $smooth > 0);
        $step = $s['step'] ?? false;
        $out['step'] = $step === true ? 'start' : (is_string($step) && in_array($step, ['start', 'middle', 'end'], true) ? $step : null);
        $out['connect'] = ($s['connectNulls'] ?? false) === true;
        $size = $s['symbolSize'] ?? ($type === 'scatter' ? 10 : 6);
        $size = is_array($size) ? ($size[0] ?? 6) : $size;
        $size = is_int($size) || is_float($size) ? max(0.0, min(60.0, (float) $size)) : 6.0;
        $hidden = $type === 'line' && (($s['showSymbol'] ?? true) === false || ($s['symbol'] ?? null) === 'none');
        $out['symbol'] = $hidden ? null : $size;
        $label = is_array($s['label'] ?? null) ? $s['label'] : [];
        if (($label['show'] ?? false) === true) {
            $template = isset($label['formatter']) ? $this->template($label['formatter'], $at.'.label.formatter') : '{c}';
            $out['label'] = [
                'position' => is_string($label['position'] ?? null) ? $label['position'] : ($type === 'bar' ? 'inside' : 'top'),
                'format' => static fn (float $v, string $category): string => strtr($template, ['{a}' => $name, '{b}' => $category, '{c}' => JsValue::string($v)]),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{0:float,1:?float,2:?array{0:string,1:float}}>  $points
     * @param  array{0:string,1:float}  $colour
     * @return array<string,mixed>
     */
    private static function seriesOf(string $type, string $name, array $points, array $colour): array
    {
        return [
            'type' => $type, 'name' => $name, 'points' => $points, 'axis' => 0, 'stack' => null, 'colour' => $colour, 'lineColour' => $colour, 'area' => null,
            'width' => 2.0, 'dash' => [], 'smooth' => false, 'step' => null, 'connect' => false, 'symbol' => 6.0, 'label' => null,
        ];
    }

    /** Counts the gaps, and checks there is something to draw. */
    private function finish(): void
    {
        $m = $this->model;
        $values = 0;
        $parts = [];
        foreach ($m->series as $s) {
            $have = [];
            foreach ($s['points'] as [$at, $v]) {
                if ($v === null) {
                    $m->missing++;
                } else {
                    $values++;
                    $have[(int) $at] = true;
                }
            }
            if ($s['stack'] !== null) {
                $parts[$s['type'].'|'.$s['axis'].'|'.$s['stack']][] = $have;
            }
        }
        if ($values === 0) {
            throw new CannotDraw('empty', 'The chart has no values.');
        }
        foreach ($parts as $stack) {
            $all = array_replace([], ...$stack);
            foreach ($stack as $have) {
                // A stack one of its series has no value for adds up to less than the whole.
                $m->incomplete = $m->incomplete || count($have) < count($all);
            }
        }
    }

    // ── small readers ────────────────────────────────────────────────────────

    /**
     * Refuses a key that is neither read nor cosmetic, by its path.
     *
     * @param  array<int|string,mixed>  $object
     * @param  list<string>  $read
     * @param  list<string>  $cosmetic
     */
    private function only(array $object, string $at, array $read, array $cosmetic): void
    {
        foreach ($object as $key => $value) {
            $key = (string) $key;
            if (in_array($key, $read, true) || in_array($key, $cosmetic, true) || in_array($key, self::COSMETIC, true) || in_array($value, [null, false, []], true)) {
                continue;
            }
            throw new CannotDraw('unsupported', $at.'.'.$key.' cannot be drawn as an image.');
        }
    }

    /**
     * One entry of `series[].data`.
     *
     * @return array{value:mixed,name:string,colour:?array{0:string,1:float}}
     */
    private function item(mixed $item, string $at): array
    {
        if (! is_array($item) || array_is_list($item)) {
            return ['value' => $item === [] ? null : $item, 'name' => '', 'colour' => null];
        }
        $this->only($item, $at, ['value', 'name', 'itemStyle'], ['groupId', 'childGroupId']);
        $style = is_array($item['itemStyle'] ?? null) ? $item['itemStyle'] : [];
        $colour = $this->own($style['color'] ?? null, $at.'.itemStyle.color');

        return ['value' => $item['value'] ?? null, 'name' => JsValue::text($item['name'] ?? null), 'colour' => $colour === null ? null : [$colour[0], $colour[1] * self::opacity($style['opacity'] ?? null)]];
    }

    /** A plain-text template; `{@column}` and styled `{name|text}` pieces are not read here. */
    private function template(mixed $formatter, string $at): string
    {
        $template = JsValue::text($formatter);
        $left = str_replace(['{value}', '{a}', '{b}', '{c}', '{d}'], '', $template);
        if (str_contains($left, '{')) {
            throw new CannotDraw('unsupported', $at.' uses a placeholder that cannot be drawn as an image.');
        }

        return $template;
    }

    /** An authored colour, or null with a note when it is one this cannot read. */
    private function own(mixed $value, string $at): ?array
    {
        return $value === null || $value === 'auto' || $value === 'inherit' ? null : $this->colour($value, $at);
    }

    /** @return ?array{0:string,1:float} */
    private function colour(mixed $value, string $at): ?array
    {
        if (is_array($value) && is_array($value['colorStops'] ?? null)) {
            // A gradient: its first colour, and a note.
            $value = $value['colorStops'][0]['color'] ?? null;
            $this->model->notes[] = $at.' is a gradient; the image uses its first colour.';
        }
        $colour = CssColour::parse($value, $this->variables);
        if ($colour === null) {
            $this->model->notes[] = $at.' is a colour the image cannot read; it uses the page\'s chart colours.';
        }

        return $colour;
    }

    /** The palette colour for a name: the next one, or the one the name already has. */
    private function next(string $name): array
    {
        return $this->named[$name] ??= $this->palette[$this->used++ % count($this->palette)];
    }

    private function budget(int $points): void
    {
        if ($points > $this->maxPoints) {
            throw new CannotDraw('too_many_points', 'The chart has more than '.$this->maxPoints.' values.');
        }
    }

    /** Numbers as ECharts labels an axis: thousands separated, as many decimals as the step needs. */
    private static function plain(?string $template): Closure
    {
        return static function (float $v, ?float $step = null) use ($template): string {
            $decimals = $step !== null && $step > 0 ? max(0, min(12, (int) ceil(-log10($step) + 1))) : 6;
            $text = JsValue::string(round($v, $decimals));
            if (preg_match('/\A(-?)(\d+)((?:\.\d+)?)\z/', $text, $m) === 1) {
                $text = $m[1].NumberFormat::groupThousands($m[2]).$m[3];
            }

            return $template === null ? $text : strtr($template, ['{value}' => $text]);
        };
    }

    /** A number, or null for a value that is not there ('-' and '' are ECharts' own blanks). */
    private static function value(mixed $v): ?float
    {
        if (is_string($v)) {
            $v = trim($v);
            $v = is_numeric($v) ? (float) $v : null;
        }

        return (is_int($v) || is_float($v)) && is_finite((float) $v) ? (float) $v : null;
    }

    /** A pie radius as a part of the space there is: `"70%"`, or pixels of a 320 px figure. */
    private static function fraction(mixed $v, float $fallback): float
    {
        if (is_string($v) && preg_match('/\A(\d+(?:\.\d+)?)%\z/', trim($v), $m) === 1) {
            return max(0.0, min(1.0, (float) $m[1] / 100));
        }
        $n = self::value($v);

        return $n === null ? $fallback : max(0.0, min(1.0, $n / 160));
    }

    private static function opacity(mixed $v): float
    {
        return is_int($v) || is_float($v) ? max(0.0, min(1.0, (float) $v)) : 1.0;
    }

    /** @return array<string,mixed> the object of a value that may be one object or a list of one */
    private static function first(mixed $v, string $what): array
    {
        if (is_array($v) && array_is_list($v)) {
            if (count($v) > 1) {
                throw new CannotDraw('unsupported', 'More than one '.$what.' cannot be drawn as an image.');
            }
            $v = $v[0] ?? [];
        }

        return is_array($v) ? $v : [];
    }

    /** Objects as arrays, at every depth. The option's depth is already checked. */
    private static function arrays(mixed $v): mixed
    {
        if ($v instanceof stdClass) {
            $v = (array) $v;
        }

        return is_array($v) ? array_map(self::arrays(...), $v) : $v;
    }
}
