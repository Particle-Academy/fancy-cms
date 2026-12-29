<?php

declare(strict_types=1);

namespace FancyCms\Charts;

use Closure;

/**
 * A chart as the painter draws it, read from a `chart` or an `echart` node by
 * {@see ChartReader}. Everything in it is drawn, or named in a note.
 *
 * An axis is `['name' => string, 'min' => ?float, 'max' => ?float, 'scale' => bool, 'show' => bool, 'format' => Closure(float, ?float $step): string]`.
 *
 * A series is `['type' => 'bar'|'line'|'scatter', 'name' => string, 'points' => list<array{0:float,1:?float,2:?string}>,
 * 'axis' => int, 'stack' => ?string, 'colour' => array{0:string,1:float}, 'lineColour' => array{0:string,1:float},
 * 'area' => ?array{0:string,1:float}, 'width' => float, 'dash' => list<float>, 'smooth' => bool, 'step' => ?string,
 * 'connect' => bool, 'symbol' => ?float, 'label' => ?array{position:string,format:Closure(float,string):string}]`.
 * A point is where it sits (a category's index, or an x value), its value (null when there is none) and its own colour.
 *
 * @internal
 */
final class ChartModel
{
    public string $title = '';

    public string $subtitle = '';

    /** @var 'top'|'bottom'|null */
    public ?string $legend = null;

    /** @var ?list<string> only these names in the legend */
    public ?array $legendNames = null;

    /** Categories run down the side and values along the bottom. */
    public bool $horizontal = false;

    /** @var ?list<string> null when the base axis carries numbers */
    public ?array $categories = null;

    public string $baseName = '';

    public bool $baseShow = true;

    public bool $baseInverse = false;

    /** Lines start at the plot's edge instead of the middle of the first category. */
    public bool $edgeToEdge = false;

    /** @var ?array<string,mixed> the axis of a base that carries numbers */
    public ?array $baseAxis = null;

    /** @var list<array<string,mixed>> one or two value axes */
    public array $axes = [];

    /** @var list<array<string,mixed>> */
    public array $series = [];

    /** @var ?array{inner:float,outer:float,start:float,clockwise:bool,label:?Closure,slices:list<array{name:string,value:float,colour:array{0:string,1:float}}>} */
    public ?array $pie = null;

    /** Values that were not there: drawn as gaps. */
    public int $missing = 0;

    /** A pie, or a stack, lacks one of its parts, so what it adds up to is not the whole. */
    public bool $incomplete = false;

    /** @var list<string> */
    public array $notes = [];

    /** @param Closure(float,?float):string $format */
    public static function axis(Closure $format, string $name = '', ?float $min = null, ?float $max = null, bool $scale = false, bool $show = true): array
    {
        return ['name' => $name, 'min' => $min, 'max' => $max, 'scale' => $scale, 'show' => $show, 'format' => $format];
    }
}
