<?php

declare(strict_types=1);

/** Static HTML CLI for the dual-renderer parity gate. No styles or added newline. */
require __DIR__.'/../src/Render/CssEmitter.php';
require __DIR__.'/../src/Render/JsValue.php';
require __DIR__.'/../src/Render/FontAssets.php';
require __DIR__.'/../src/Exceptions/FontResolutionException.php';
require __DIR__.'/../src/Render/ImageAssets.php';
require __DIR__.'/../src/Render/PageRenderer.php';
require __DIR__.'/../src/Render/TextWrap.php';
require __DIR__.'/../src/Render/Infographics.php';
require __DIR__.'/../src/Render/Inputs.php';
require __DIR__.'/../src/Data/PageInputs.php';
require __DIR__.'/../src/Render/NumberFormat.php';
require __DIR__.'/../src/Render/DateFormat.php';
require __DIR__.'/../src/Islands/IslandCatalogue.php';
require __DIR__.'/../src/Document/Ordering.php';
require __DIR__.'/../src/Document/Icons.php';
require __DIR__.'/../src/Document/Decorative.php';
require __DIR__.'/../src/Document/PageJson.php';

use FancyCms\Document\PageJson;
use FancyCms\Exceptions\FontResolutionException;
use FancyCms\Render\PageRenderer;

$path = $argv[1] ?? null;
if ($path === null || ! is_file($path)) {
    fwrite(STDERR, "usage: php bin/render-html.php <doc.json> [host-assets.json] [data.json] [inputs.json] [viewport|container]\n");
    exit(2);
}
try {
    $doc = PageJson::decodeDocument((string) file_get_contents($path));
} catch (JsonException|InvalidArgumentException) {
    fwrite(STDERR, "invalid JSON\n");
    exit(2);
}
$manifest = [];
if (isset($argv[2])) {
    if (! is_file($argv[2])) {
        fwrite(STDERR, "missing asset manifest\n");
        exit(2);
    }
    try {
        $manifest = json_decode((string) file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest)) {
            throw new InvalidArgumentException('asset manifest must be an object');
        }
    } catch (JsonException|InvalidArgumentException) {
        fwrite(STDERR, "invalid asset manifest\n");
        exit(2);
    }
}
// Optional data context, decoded with objects kept as objects so a JSON object
// and a JSON array stay distinguishable, as they are to the React renderer.
$data = [];
if (isset($argv[3])) {
    try {
        $decoded = is_file($argv[3]) ? json_decode((string) file_get_contents($argv[3]), false, 512, JSON_THROW_ON_ERROR) : null;
        if (! $decoded instanceof stdClass) {
            throw new InvalidArgumentException('data must be an object');
        }
        $data = (array) $decoded;
    } catch (JsonException|InvalidArgumentException) {
        fwrite(STDERR, "invalid data context\n");
        exit(2);
    }
}
// Optional page input values (PageInputs), decoded the same way.
$inputs = [];
if (isset($argv[4])) {
    try {
        $decoded = is_file($argv[4]) ? json_decode((string) file_get_contents($argv[4]), false, 512, JSON_THROW_ON_ERROR) : null;
        if (! $decoded instanceof stdClass) {
            throw new InvalidArgumentException('inputs must be an object');
        }
        $inputs = (array) $decoded;
    } catch (JsonException|InvalidArgumentException) {
        fwrite(STDERR, "invalid inputs\n");
        exit(2);
    }
}
try {
    echo PageRenderer::render($doc, $data, static fn (string $handle): mixed => $manifest[$handle] ?? null, inputs: $inputs, breakpoints: $argv[5] ?? 'viewport')['html'];
} catch (FontResolutionException $e) {
    // A structured font needs a host resolver, which this CLI has none of.
    fwrite(STDERR, $e->reason."\n");
    exit(3);
}
