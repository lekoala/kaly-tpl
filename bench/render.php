<?php

declare(strict_types=1);

use Kaly\Tpl\ViewEngine;

require dirname(__DIR__) . '/vendor/autoload.php';

$variants = ['each', 'inc', 'list', 'inline'];
$engine = new ViewEngine(__DIR__ . '/fixtures');
$times = array_fill_keys($variants, []);
$hashes = [];
$opcache = function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false);

for ($round = 0; $round <= 20; $round++) {
    $sections = [];
    for ($s = 0; $s < 50; $s++) {
        $items = [];
        for ($i = 0; $i < 10; $i++) {
            $items[] = [
                'name' => "Item <$s-$i> & \"quoted\"",
                'price' => (1000 * $s) + (37 * $i) + $round,
                'note' => "Note's <tag> & $round",
            ];
        }
        $sections[] = ['title' => "Section <$s>", 'items' => $items];
    }

    $expected = null;
    foreach ($variants as $variant) {
        $start = hrtime(true);
        $html = (string) $engine->render('page', ['sections' => $sections, 'variant' => $variant]);
        $elapsed = (hrtime(true) - $start) / 1e6;
        $expected ??= $html;
        if ($html !== $expected || substr_count($html, '<li>') !== 500) {
            throw new RuntimeException("Unexpected output for $variant in round $round.");
        }
        if ($round > 0) {
            $times[$variant][] = $elapsed;
        }
    }
    $hashes[] = hash('sha256', $expected);
    // Rotate the starting variant to balance execution order.
    $variants[] = array_shift($variants);
}

if (count(array_unique($hashes)) !== count($hashes)) {
    throw new RuntimeException('Different data produced identical output.');
}

if ($opcache) {
    foreach (glob(__DIR__ . '/fixtures/*.phtml') as $file) {
        if (!opcache_is_script_cached($file)) {
            throw new RuntimeException(
                "OPcache did not cache $file. Check the configuration or retry after a few seconds.",
            );
        }
    }
}

$medians = [];
foreach ($times as $variant => $samples) {
    sort($samples);
    $middle = intdiv(count($samples), 2);
    $medians[$variant] = round(($samples[$middle - 1] + $samples[$middle]) / 2, 3);
}

echo
    json_encode([
        'php' => PHP_VERSION,
        'opcache' => $opcache,
        'warm_median_ms' => $medians,
        'output_sha256' => hash('sha256', implode($hashes)),
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
    PHP_EOL;
