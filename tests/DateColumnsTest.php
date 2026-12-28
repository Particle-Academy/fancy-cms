<?php

declare(strict_types=1);

namespace FancyCms\Tests\DateColumnsTest;

use FancyCms\Document\PageDoc;
use FancyCms\Document\PageJson;
use FancyCms\Document\PageOp;
use FancyCms\Islands\IslandCatalogue;
use FancyCms\Render\CssEmitter;
use FancyCms\Render\DateFormat;
use FancyCms\Render\Infographics;
use FancyCms\Render\PageRenderer;

/**
 * Date and one-line table columns: the PHP half of the shared spec.
 * tests/fixtures/date-columns.json is byte-identical in
 * @particle-academy/fancy-cms-ui, whose suite makes the same checks.
 *
 * Everything runs under time zones on both sides of UTC: a calendar date that
 * went through a timestamp would move by a day in one of them.
 */
const ZONES = ['Pacific/Kiritimati', 'America/Los_Angeles', 'UTC'];

function fixture(): object {
    return json_decode((string) file_get_contents(__DIR__.'/fixtures/date-columns.json'), false, 512, JSON_THROW_ON_ERROR);
}

/** A document exactly as a host decodes one from storage. */
function doc(array $nodes, array $meta = []): array {
    $map = new \stdClass;
    foreach ($nodes as $node) {
        $map->{$node->id} = $node;
    }

    return PageJson::decodeDocument((string) json_encode([
        'id' => 'dates', 'seq' => 0, 'meta' => ['title' => 'Dates', 'slug' => '/', 'scrollMode' => 'smooth', ...$meta],
        'theme' => ['name' => 'default'], 'breakpoints' => ['base', 'md', 'lg'], 'nodes' => $map,
    ], JSON_THROW_ON_ERROR));
}

function table(mixed $columns): object {
    return (object) ['id' => 't', 'type' => 'table', 'parent' => null, 'order' => 'a', 'props' => (object) ['columns' => $columns, 'rows' => []], 'style' => ['base' => new \stdClass]];
}

function zonedCases(): iterable {
    foreach (ZONES as $zone) {
        foreach (fixture()->cases as $case) {
            yield $case->name.' ('.$zone.')' => [$zone, $case];
        }
    }
}

beforeEach(function () {
    $this->zone = date_default_timezone_get();
});

afterEach(function () {
    date_default_timezone_set($this->zone);
});

test('prints every shared date in every language and style', function (string $zone) {
    date_default_timezone_set($zone);
    $covered = [];
    foreach (fixture()->formats as [$value, $style, $locale, $text]) {
        $this->assertSame($text, DateFormat::format($value, $style, $locale), "$value $style $locale");
        $covered[$locale.$style.substr($value, 5, 2)] = true;
    }
    $this->assertCount(5 * 3 * 12, $covered);
})->with(ZONES);

test('takes nothing else for a date', function () {
    foreach (fixture()->notDates as $value) {
        $this->assertNull(DateFormat::format($value, 'medium', 'en'), (string) json_encode($value));
    }
});

test('orders dates and date-times by time', function (string $zone) {
    date_default_timezone_set($zone);
    $expected = fixture()->chronological;
    $shuffled = array_reverse($expected);
    usort($shuffled, static fn (string $a, string $b): int => DateFormat::instant($a) <=> DateFormat::instant($b));
    $this->assertSame($expected, $shuffled);
    $this->assertSame(DateFormat::instant('2026-12-03'), DateFormat::instant('2026-12-03T00:00:00Z'));
    $this->assertSame(DateFormat::instant('2026-12-03T10:00:00.5Z'), DateFormat::instant('2026-12-03T11:00:00.500+01:00'));
})->with(ZONES);

test('renders the shared case', function (string $zone, object $case) {
    date_default_timezone_set($zone);
    $this->assertSame($case->html, PageRenderer::render(doc($case->nodes, (array) $case->meta), (array) $case->data)['html']);
})->with(fn (): iterable => zonedCases());

test('reads the language of a tag and falls back to English', function () {
    foreach (fixture()->locales as [$raw, $locale]) {
        $this->assertSame($locale, DateFormat::locale($raw), (string) json_encode($raw));
    }
});

test('falls back to the medium style', function () {
    $this->assertSame(
        ['short', 'medium', 'long', 'medium', 'medium', 'medium', 'medium'],
        array_map(DateFormat::style(...), ['short', 'medium', 'long', 'full', null, 1, 'constructor']),
    );
});

test('the page language is set with set_meta, and must be text', function () {
    $case = fixture()->cases[0];
    $doc = doc($case->nodes);
    $this->assertSame([], PageOp::validate(['t' => 'set_meta', 'patch' => ['locale' => 'de-AT']]));
    $german = PageDoc::apply($doc, ['t' => 'set_meta', 'patch' => ['locale' => 'de-AT']]);
    $this->assertStringContainsString('3. Dez. 2026', PageRenderer::render($german, (array) $case->data)['html']);
    // Unknown languages are allowed (they print English); a value that is not text is a mistake.
    $this->assertSame([], PageDoc::validate(doc($case->nodes, ['locale' => 'fr'])));
    $this->assertSame([], PageDoc::validate(doc($case->nodes, ['locale' => null])));
    $this->assertSame('$.meta.locale', PageDoc::validate(doc($case->nodes, ['locale' => 5]))[0]['path']);
});

test('a page without a meta record still prints dates', function () {
    $case = fixture()->cases[0];
    $doc = doc($case->nodes);
    unset($doc['meta']);
    $this->assertSame($case->html, PageRenderer::render($doc, (array) $case->data)['html']);
});

test('the one-line rule is the shared block, sent only when a column can use it', function () {
    $this->assertSame(fixture()->nowrapCss, Infographics::NOWRAP_CSS);
    $plain = CssEmitter::BASE_CSS."\n\n".Infographics::CSS."\n";
    $withRule = CssEmitter::BASE_CSS."\n\n".Infographics::CSS."\n\n".Infographics::NOWRAP_CSS."\n";
    $date = ['key' => 'a', 'format' => 'date'];
    $sends = [[$date], [['key' => 'a'], ['key' => 'b', 'nowrap' => true]], ['$bind' => 'columns'], [['$bind' => 'column'], ['key' => 'b', 'format' => 'date', 'nowrap' => 'no']]];
    $omits = [[['key' => 'a']], [['key' => 'a', 'format' => 'number']], [$date + ['nowrap' => false]], [['format' => 'date']], null, 'date', [null, 'date']];
    foreach ($sends as $columns) {
        $this->assertSame($withRule, CssEmitter::emit(doc([table($columns)])), (string) json_encode($columns));
    }
    foreach ($omits as $columns) {
        $this->assertSame($plain, CssEmitter::emit(doc([table($columns)])), (string) json_encode($columns));
    }
    $kpi = table([$date]);
    $kpi->type = 'kpi';
    $this->assertSame($plain, CssEmitter::emit(doc([$kpi])));
});

test('the catalogue offers the date format to table columns and nowhere else', function () {
    $catalogue = json_decode((string) json_encode(IslandCatalogue::builtin()->toArray()), true);
    $column = $catalogue['types']['table']['props']['properties']['columns']['items']['properties'];
    $this->assertSame(['number', 'currency', 'percent', 'date'], $column['format']['enum']);
    $this->assertSame(['short', 'medium', 'long'], $column['dateStyle']['enum']);
    $this->assertSame('boolean', $column['nowrap']['type']);
    $this->assertSame(['number', 'currency', 'percent'], $catalogue['$defs']['format']['enum']);
});

test('the shared spec matches the ui copy when the sibling is checked out', function () {
    $theirs = dirname(__DIR__, 2).'/fancy-cms-ui/tests/fixtures/date-columns.json';
    if (! is_file($theirs)) {
        $this->markTestSkipped('fancy-cms-ui is not checked out beside this repo.');
    }
    $this->assertSame(file_get_contents($theirs), file_get_contents(__DIR__.'/fixtures/date-columns.json'));
});
