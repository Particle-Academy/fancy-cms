<?php

declare(strict_types=1);

namespace FancyCms\Charts;

use FancyCms\Render\CssEmitter;
use FancyCms\Render\JsValue;
use FancyCms\Render\PageRenderer;
use FinePrint\Exceptions\RefusedException;
use FinePrint\Limits;
use FinePrint\Render\Drawing;
use InvalidArgumentException;
use stdClass;

/**
 * A page's `chart` or `echart` node as a PNG image, for a place that runs no
 * JavaScript: an email, a document.
 *
 *     $image = ChartImage::render($node, $data, ['theme' => $doc['theme'], 'width' => 560]);
 *     if ($image->drawn()) {
 *         // $image->png, $image->alt, $image->width, $image->height
 *     } else {
 *         // $image->reason: send the numbers as a table instead
 *     }
 *
 * Pure PHP, drawn with `particle-academy/fine-print` (0.10 or newer), an
 * optional package. Draws line, area, bar and column charts (also stacked,
 * sideways, and bars with lines), pies, donuts and scatter plots. A chart with
 * anything else in it gives no image and the reason: never a picture with a
 * part left out.
 *
 * Mail programs often block images, so send the numbers as a table as well.
 */
final class ChartImage
{
    /** What `options` takes, with the defaults. `null` means "from the node" or "from the page". */
    public const DEFAULTS = [
        'width' => 640,
        'height' => null,
        'density' => 2.0,
        'background' => '#ffffff',
        'color' => '#334155',
        'colors' => null,
        'theme' => null,
        'title' => true,
        'fontSize' => 12.0,
        'labels' => [],
        'limits' => [],
    ];

    public const LIMITS = ['points' => 5000, 'text' => 2000, 'pixels' => 4_000_000, 'seconds' => 5.0, 'bytes' => 128 * 1024 * 1024];

    /** The words the image itself adds. `{value}` is a number. */
    public const LABELS = [
        'missing' => 'Some values are missing. They are left blank.',
        'incomplete' => 'Some values are missing, so the totals are incomplete.',
        'axisStart' => 'The axis starts at {value}, not at zero.',
    ];

    /** The figure's own palette (Infographics::CSS): a page variable, and the colour without one. */
    private const PALETTE = [
        ['--cms-color-primary', '#7c3aed'], ['--cms-chart-teal', '#0f766e'], ['--cms-chart-orange', '#c2410c'],
        ['--cms-chart-blue', '#1d4ed8'], ['--cms-chart-pink', '#be185d'], ['--cms-chart-lime', '#4d7c0f'],
    ];

    private const HEIGHTS = ['sm' => 220, 'lg' => 420];

    /**
     * @param  array<string,mixed>|stdClass  $node  the node, with `type` and `props`
     * @param  array<string,mixed>  $data  what its `$bind`s read, as for `PageRenderer::render()`
     * @param  array<string,mixed>  $options
     *   - `width`, `height`: the size in CSS pixels; the height defaults to the node's own
     *   - `density`: image pixels per CSS pixel
     *   - `background`, `color`: the paper and the text, as CSS colours
     *   - `colors`: the series colours; without it the page's chart colours are used
     *   - `theme`: the page's `theme`, which holds those colours
     *   - `title`: false when the title is already written beside the image
     *   - `fontSize`: the labels' size in CSS pixels
     *   - `labels`: the words of LABELS, in the reader's language
     *   - `limits`: the values of LIMITS: `points` (values in the chart), `text` (bytes in one text), `pixels` (in the
     *     image, so width x height x density twice), `seconds` and `bytes` (of memory) for the drawing
     *
     * @throws InvalidArgumentException for an option that is not one of these, or a value it cannot take
     */
    public static function render(array|stdClass $node, array $data = [], array $options = []): ChartImageResult
    {
        $o = self::options($options);
        $node = (array) $node;
        $type = $node['type'] ?? null;
        $props = [];
        foreach ((array) ($node['props'] ?? []) as $key => $value) {
            $props[$key] = self::bound($value, $data, 0);
        }
        $title = JsValue::text($props['title'] ?? null);
        $summary = JsValue::text($type === 'echart' ? ($props['summary'] ?? null) : null);
        $alt = trim($title.($title !== '' && $summary !== '' && preg_match('/[.!?:]\s*\z/u', $title) !== 1 ? '. ' : ' ').$summary);
        $alt = $alt !== '' ? $alt : null;
        $height = $o['height'] ?? self::height($type, $props);
        $notes = $alt === null ? ['The node has neither a title nor a summary, so the image has no alternative text.'] : [];

        try {
            if (! class_exists(Drawing::class)) {
                throw new CannotDraw('missing_package', 'Install particle-academy/fine-print 0.10 or newer to draw charts as images.');
            }
            if ($type !== 'chart' && $type !== 'echart') {
                throw new CannotDraw('invalid', 'The node is not a chart or an echart.');
            }
            $variables = self::variables($o['theme']);
            [$palette, $unread] = self::palette($o['colors'], $variables);
            $notes = [...$notes, ...$unread];
            $model = ChartReader::read($type, $props, $palette, $variables, $o['limits']['points']);
            if (! $o['title']) {
                $model->title = $model->subtitle = '';
            } elseif ($model->title === '') {
                $model->title = $title;
            }
            self::checkText($model, $o['labels'], $o['limits']['text']);
            // The size is judged here, before the image takes any memory.
            $drawing = new Drawing((float) $o['width'], (float) $height, $o['density'], $o['background'], new Limits(
                memoryBytes: $o['limits']['bytes'],
                maxRenderPixels: $o['limits']['pixels'],
                renderTimeSeconds: $o['limits']['seconds'],
            ));
            $written = ChartPainter::paint($drawing, $model, $o['color'], $o['background'], $o['fontSize'], $o['labels']);
            $png = $drawing->png();
        } catch (CannotDraw $e) {
            return new ChartImageResult(null, $alt, $o['width'], $height, $e->reason, $e->getMessage(), $notes);
        } catch (RefusedException $e) {
            $reason = ['too_many_pixels' => 'too_many_pixels', 'time_budget' => 'too_slow', 'memory_budget' => 'too_much_memory', 'text_glyph' => 'text'][$e->reason] ?? 'missing_package';

            return new ChartImageResult(null, $alt, $o['width'], $height, $reason, $e->getMessage(), $notes);
        }
        if ($alt !== null && $written !== []) {
            $alt = rtrim($alt).(preg_match('/[.!?]\z/u', $alt) === 1 ? ' ' : '. ').implode(' ', $written);
        }

        return new ChartImageResult($png, $alt, $o['width'], $height, notes: array_values(array_unique([...$notes, ...array_values($model->notes), ...$written])));
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array{width:int,height:?int,density:float,background:string,color:string,colors:?array,theme:mixed,title:bool,fontSize:float,labels:array<string,string>,limits:array{points:int,text:int,pixels:int,seconds:float,bytes:int}}
     */
    private static function options(array $options): array
    {
        $bad = static fn (string $name, string $want): InvalidArgumentException => new InvalidArgumentException('[fancy-cms] The chart image option "'.$name.'" '.$want.'.');
        foreach ([[$options, self::DEFAULTS, ''], [(array) ($options['labels'] ?? []), self::LABELS, 'labels.'], [(array) ($options['limits'] ?? []), self::LIMITS, 'limits.']] as [$given, $known, $in]) {
            foreach (array_keys($given) as $name) {
                if (! array_key_exists($name, $known)) {
                    throw $bad($in.$name, 'does not exist');
                }
            }
        }
        $o = [...self::DEFAULTS, ...$options];
        $o['labels'] = [...self::LABELS, ...(array) $o['labels']];
        $o['limits'] = [...self::LIMITS, ...(array) $o['limits']];
        foreach (['width', 'height'] as $name) {
            if ($o[$name] !== null && (! is_int($o[$name]) || $o[$name] < 1)) {
                throw $bad($name, 'must be a whole number above zero');
            }
        }
        $o['width'] ??= self::DEFAULTS['width'];
        foreach ([['density', $o['density']], ['fontSize', $o['fontSize']], ...array_map(static fn (string $k): array => ['limits.'.$k, $o['limits'][$k]], array_keys(self::LIMITS))] as [$name, $value]) {
            if (! (is_int($value) || is_float($value)) || ! is_finite((float) $value) || $value <= 0) {
                throw $bad($name, 'must be a number above zero');
            }
        }
        $o['density'] = (float) $o['density'];
        $o['fontSize'] = (float) $o['fontSize'];
        foreach (['points', 'text', 'pixels', 'bytes'] as $name) {
            $o['limits'][$name] = (int) $o['limits'][$name];
        }
        $o['limits']['seconds'] = (float) $o['limits']['seconds'];
        foreach ($o['labels'] as $name => $text) {
            if (! is_string($text)) {
                throw $bad('labels.'.$name, 'must be text');
            }
        }
        foreach (['background', 'color'] as $name) {
            $colour = CssColour::parse($o[$name]);
            if ($colour === null || $colour[1] < 1.0) {
                throw $bad($name, 'must be an opaque CSS colour');
            }
            $o[$name] = $colour[0];
        }
        if ($o['colors'] !== null && (! is_array($o['colors']) || $o['colors'] === [])) {
            throw $bad('colors', 'must be a list of CSS colours');
        }
        $o['title'] = (bool) $o['title'];

        return $o;
    }

    /** The height the page gives the chart (Infographics::CSS, and echartModel in fancy-cms-ui). */
    private static function height(mixed $type, array $props): int
    {
        if ($type === 'echart') {
            $height = $props['height'] ?? null;

            return (is_int($height) || is_float($height)) && is_finite((float) $height) ? (int) min(800, max(160, round($height))) : 320;
        }
        $size = $props['size'] ?? null;

        return is_string($size) ? (self::HEIGHTS[$size] ?? 320) : 320;
    }

    /** @return array<string,string> the page's CSS variables */
    private static function variables(mixed $theme): array
    {
        $out = [];
        foreach (CssEmitter::themeVariables($theme) as $name => $value) {
            $out[strtolower($name)] = is_string($value) ? $value : JsValue::string($value);
        }

        return $out;
    }

    /**
     * @param  ?array<mixed>  $colours
     * @param  array<string,string>  $variables
     * @return array{0:list<array{0:string,1:float}>,1:list<string>}
     */
    private static function palette(?array $colours, array $variables): array
    {
        $palette = [];
        $notes = [];
        if ($colours !== null) {
            foreach ($colours as $colour) {
                $palette[] = CssColour::parse($colour, $variables) ?? throw new InvalidArgumentException('[fancy-cms] The chart image option "colors" holds a colour the image cannot read.');
            }

            return [$palette, []];
        }
        foreach (self::PALETTE as [$variable, $fallback]) {
            $colour = isset($variables[$variable]) ? CssColour::parse($variables[$variable], $variables) : [$fallback, 1.0];
            if ($colour === null) {
                $notes[] = 'The page\'s '.$variable.' is a colour the image cannot read; it uses '.$fallback.'.';
            }
            $palette[] = $colour ?? [$fallback, 1.0];
        }

        return [$palette, $notes];
    }

    /** Every word the chart may write, checked before anything is drawn. */
    private static function checkText(ChartModel $m, array $labels, int $longest): void
    {
        $texts = [
            'the title' => [$m->title, $m->subtitle],
            'an axis name' => [$m->baseName, ...array_column($m->axes, 'name')],
            'a category' => $m->categories ?? [],
            'a series name' => array_column($m->series, 'name'),
            'a slice' => array_column($m->pie['slices'] ?? [], 'name'),
            'the image\'s own words' => array_values($labels),
        ];
        foreach ($texts as $where => $list) {
            foreach ($list as $text) {
                if (strlen($text) > $longest) {
                    throw new CannotDraw('text', 'There are more than '.$longest.' bytes of text in '.$where.'.');
                }
                $missing = $text === '' ? [] : Drawing::undrawable($text);
                if ($missing !== []) {
                    throw new CannotDraw('text', 'The image\'s font cannot draw '.sprintf('U+%04X', mb_ord($missing[0], 'UTF-8')).' in '.$where.'.');
                }
            }
        }
    }

    /** `$bind`s at any depth, as the browser resolves an `echart` option. */
    private static function bound(mixed $value, array $data, int $depth): mixed
    {
        if ($depth > 64 || (! is_array($value) && ! $value instanceof stdClass)) {
            return $value;
        }
        $record = (array) $value;
        if (is_string($record['$bind'] ?? null)) {
            return PageRenderer::bound($value, $data);
        }
        $out = [];
        foreach ($record as $key => $entry) {
            $out[$key] = self::bound($entry, $data, $depth + 1);
        }

        return $value instanceof stdClass ? (object) $out : $out;
    }
}
