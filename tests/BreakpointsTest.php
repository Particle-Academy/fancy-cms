<?php

declare(strict_types=1);

namespace FancyCms\Tests\BreakpointsTest;

use FancyCms\Document\PageJson;
use FancyCms\Render\CssEmitter;
use FancyCms\Render\Infographics;
use FancyCms\Render\Inputs;
use FancyCms\Render\PageRenderer;
use InvalidArgumentException;

/**
 * The $breakpoints option: md and lg follow the window (default) or the page's
 * own container. tests/fixtures/breakpoints.json is byte-identical in
 * @particle-academy/fancy-cms-ui, whose suite makes the same checks.
 */
function fixture(): object {
    return json_decode((string) file_get_contents(__DIR__.'/fixtures/breakpoints.json'), false, 512, JSON_THROW_ON_ERROR);
}

function doc(): array {
    return PageJson::decodeDocument((string) json_encode(fixture()->doc, JSON_THROW_ON_ERROR));
}

function viewportCss(): string {
    return CssEmitter::BASE_CSS."\n\n".Infographics::CSS."\n\n".fixture()->viewport->rules;
}

test('viewport, the default, prints exactly what it printed before the option existed', function () {
    foreach ([PageRenderer::render(doc()), PageRenderer::render(doc(), breakpoints: 'viewport')] as $page) {
        $this->assertSame(viewportCss(), $page['css']);
        $this->assertSame(fixture()->viewport->html, $page['html']);
    }
    $this->assertSame(viewportCss(), CssEmitter::emit(doc()));
});

test('container writes the same rules against one element around the page', function () {
    $fixture = fixture();
    $this->assertSame($fixture->containerCss, CssEmitter::PAGE_CONTAINER_CSS);
    $css = CssEmitter::BASE_CSS."\n\n".$fixture->containerCss."\n\n".Infographics::CSS."\n\n".$fixture->container->rules;
    $page = PageRenderer::render(doc(), breakpoints: 'container');
    $this->assertSame($css, $page['css']);
    $this->assertSame($css, CssEmitter::emit(doc(), breakpoints: 'container'));
    $this->assertSame($fixture->container->html, $page['html']);
});

test('container leaves no window-width rule in any page stylesheet; print stays print', function () {
    preg_match_all('/@media[^{]*/', CssEmitter::emit(doc(), breakpoints: 'container'), $media);
    $this->assertSame(['@media print '], $media[0]);
    foreach ([CssEmitter::BASE_CSS, CssEmitter::PAGE_CONTAINER_CSS, Infographics::CSS, Infographics::NOWRAP_CSS, Inputs::CSS] as $shared) {
        $this->assertDoesNotMatchRegularExpression('/@media|@container/', str_replace('@media print', '', $shared));
    }
});

test('container wraps an empty page too, and sends it no stylesheet', function () {
    $page = PageRenderer::render(['nodes' => [], 'theme' => [], 'breakpoints' => ['base']], breakpoints: 'container');
    $this->assertSame(['html' => '<div data-cms-page=""></div>', 'css' => ''], $page);
});

test('a mode it does not know is refused', function () {
    expect(fn () => CssEmitter::emit(doc(), breakpoints: 'panel'))->toThrow(InvalidArgumentException::class, 'breakpoints must be "viewport" or "container"');
    expect(fn () => PageRenderer::render(doc(), breakpoints: 'panel'))->toThrow(InvalidArgumentException::class, 'breakpoints must be "viewport" or "container"');
});

test('the option is never read from the document', function () {
    $doc = doc();
    $doc['breakpointMode'] = $doc['meta']['breakpoints'] = 'container';
    $this->assertSame(viewportCss(), CssEmitter::emit($doc));
});

test('the shared spec matches the ui copy when the sibling is checked out', function () {
    $theirs = dirname(__DIR__, 2).'/fancy-cms-ui/tests/fixtures/breakpoints.json';
    if (! is_file($theirs)) {
        $this->markTestSkipped('fancy-cms-ui is not checked out beside this repo.');
    }
    $this->assertSame(file_get_contents($theirs), file_get_contents(__DIR__.'/fixtures/breakpoints.json'));
});
