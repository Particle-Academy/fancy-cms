<?php

declare(strict_types=1);

namespace FancyCms\Charts;

use RuntimeException;

/**
 * Why a chart is not drawn. Never leaves the package: {@see ChartImage::render()}
 * turns it into a result without an image.
 *
 * @internal
 */
final class CannotDraw extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
