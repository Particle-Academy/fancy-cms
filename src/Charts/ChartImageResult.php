<?php

declare(strict_types=1);

namespace FancyCms\Charts;

/**
 * What {@see ChartImage::render()} returns: an image, or the reason there is none.
 */
final class ChartImageResult
{
    /**
     * Every value of `reason`:
     *
     * | reason | meaning |
     * |---|---|
     * | `missing_package` | `particle-academy/fine-print` 0.10 or newer is not installed |
     * | `invalid` | the node is not a chart, or its option breaks a rule (`EchartOption::errors()`) |
     * | `empty` | there are no rows, or no values in them |
     * | `unsupported` | the chart uses something the image cannot show |
     * | `text` | the bundled font cannot draw a character of the chart's text, or a text is too long |
     * | `too_small` | the chart does not fit the size asked for |
     * | `too_many_points`, `too_many_pixels`, `too_slow`, `too_much_memory` | a limit was reached |
     */
    public const REASONS = [
        'missing_package', 'invalid', 'empty', 'unsupported', 'text', 'too_small',
        'too_many_points', 'too_many_pixels', 'too_slow', 'too_much_memory',
    ];

    /**
     * @param  ?string  $png  the image, or null when there is none
     * @param  ?string  $alt  the text for the image's `alt`, or null when the node has neither a title nor a summary
     * @param  int  $width  the size to show the image at, in CSS pixels (not multiplied by the density)
     * @param  ?string  $reason  one of REASONS when there is no image
     * @param  ?string  $message  the reason in words, for a log
     * @param  list<string>  $notes  what a reader of the image should know: shortened labels, missing values, a missing alternative text
     */
    public function __construct(
        public readonly ?string $png,
        public readonly ?string $alt,
        public readonly int $width,
        public readonly int $height,
        public readonly ?string $reason = null,
        public readonly ?string $message = null,
        public readonly array $notes = [],
    ) {}

    /** Whether there is an image. When not, send the numbers as a table. */
    public function drawn(): bool
    {
        return $this->png !== null;
    }
}
