<?php

declare(strict_types=1);

namespace FancyCms\Tests\ImageRadiusTest;

use FancyCms\Render\PageRenderer;
use FancyCms\Tests\Support\PageFixtures as F;

test('a radius on an image node reaches the picture, not only its wrapper', function () {
    $node = array_replace(F::node('photo', null), [
        'type' => 'image',
        'props' => ['src' => '/photo.jpg', 'alt' => 'A photo'],
        'style' => ['base' => ['radius' => ['value' => 24, 'unit' => 'px']]],
    ]);
    $page = PageRenderer::render(array_replace(F::doc(), ['nodes' => ['photo' => $node]]));

    // The radius is written on the wrapper, and the picture is its direct child.
    expect($page['html'])->toMatch('~<[a-z]+ data-cms="photo"[^>]*><img ~');
    expect($page['css'])->toMatch('~\[data-cms="photo"\][^{]*\{[^}]*border-radius: 24px;~');

    // A wrapper does not clip its child, so the picture must take the radius itself.
    preg_match('~:where\(\[data-cms\] > img\) \{([^}]*)\}~', $page['css'], $rule);
    expect($rule[1] ?? '')->toContain('border-radius: inherit;');
});
