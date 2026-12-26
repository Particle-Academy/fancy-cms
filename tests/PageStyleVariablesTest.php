<?php

declare(strict_types=1);

namespace FancyCms\Tests\PageStyleVariablesTest;

use FancyCms\Render\CssEmitter;
use FancyCms\Render\Infographics;
use FancyCms\Render\Inputs;
use FancyCms\Tests\Support\PageFixtures as F;

/**
 * The base stylesheet's fixed colours are `--cms-page_*` variables whose
 * fallback is the colour they replaced. The fixture is byte-identical in
 * @particle-academy/fancy-cms-ui, whose suite makes the same checks.
 */
function fixture(): array {
    return json_decode((string) file_get_contents(__DIR__.'/fixtures/page-style-variables.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** What the page-style variables compute to when only `$set` is set. */
function computed(string $css, array $set = []): string {
    return (string) preg_replace_callback('/var\((--cms-page_[a-z-]+), (#[0-9a-f]+)\)/', static fn (array $m): string => $set[$m[1]] ?? $m[2], $css);
}

function ruleOf(string $css, string $selector): string {
    $start = strpos($css, $selector." {\n");
    test()->assertNotFalse($start, $selector);

    return substr($css, $start, strpos($css, "\n}", $start) - $start);
}

function variables(): iterable {
    foreach (fixture()['variables'] as $variable) {
        yield $variable['name'] => [$variable];
    }
}

test('unset page-style variables compute to exactly the previous stylesheet', function () {
    $this->assertStringContainsString('var(--cms-page_', CssEmitter::BASE_CSS);
    $this->assertSame(fixture()['literalBaseCssSha256'], hash('sha256', computed(CssEmitter::BASE_CSS)));
});

test('the page-style variables are exactly the ones in the shared fixture', function () {
    preg_match_all('/var\((--cms-page_[^,)]+)/', CssEmitter::BASE_CSS, $used);
    $names = array_column(fixture()['variables'], 'name');
    sort($used[1]);
    sort($names);
    $this->assertSame($names, $used[1]);
});

test('a page-style variable changes its own declaration and nothing else', function (array $variable) {
    $before = computed(CssEmitter::BASE_CSS);
    $after = computed(CssEmitter::BASE_CSS, [$variable['name'] => 'rebeccapurple']);
    $lines = explode("\n", ruleOf($before, $variable['selector']));
    $declaration = array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '  '.$variable['property'].': ')))[0];
    $this->assertStringContainsString($variable['fallback'], $declaration);
    $changed = str_replace($variable['fallback'], 'rebeccapurple', $declaration);
    $this->assertStringContainsString($changed, ruleOf($after, $variable['selector']));
    $this->assertSame([$changed], array_values(array_diff_assoc(explode("\n", $after), explode("\n", $before))));
})->with(fn (): iterable => variables());

test('no page stylesheet has a colour outside a var fallback', function () {
    foreach ([CssEmitter::BASE_CSS, Infographics::CSS, Inputs::CSS] as $css) {
        $rest = (string) preg_replace('/var\(--cms-[a-z0-9_-]+, #[0-9a-f]{3,8}\)/', '', $css);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|\b(?:rgb|hsl)a?\(/i', $rest);
    }
});

test('a document theme cannot set a page-style variable', function () {
    $doc = F::doc();
    $doc['theme'] = fixture()['collidingTheme'];
    $root = ruleOf(CssEmitter::emit($doc), ':root');
    $this->assertStringContainsString('--cms-callout-info: red;', $root);
    $this->assertStringNotContainsString('_', $root);
    foreach (array_keys(iterator_to_array(variables())) as $name) {
        $this->assertStringNotContainsString($name.':', $root);
    }
});
