<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Componenta\Stdlib\StringIterator;

foreach ([5000, 10000, 20000] as $length) {
    $value = str_repeat('Aβ漢🙂', intdiv($length, 4));
    $started = hrtime(true);
    $baselineBytes = 0;
    for ($i = 0; $i < $length; ++$i) {
        $baselineBytes += strlen(mb_substr($value, $i, 1, 'UTF-8'));
    }
    $baseline = (hrtime(true) - $started) / 1e6;

    $started = hrtime(true);
    $iteratorBytes = 0;
    foreach (new StringIterator($value) as $character) {
        $iteratorBytes += strlen($character);
    }
    $optimized = (hrtime(true) - $started) / 1e6;

    if ($baselineBytes !== $iteratorBytes || $iteratorBytes !== strlen($value)) {
        throw new RuntimeException('Traversal did not read all bytes.');
    }

    printf("UTF-8 characters=%d baseline_ms=%.3f iterator_ms=%.3f\n", $length, $baseline, $optimized);

    foreach (['peek', 'read'] as $mode) {
        $iterator = new StringIterator($value);
        $started = hrtime(true);
        $bytes = 0;
        for ($i = 0; $i < $length; ++$i) {
            $bytes += strlen($mode === 'peek' ? $iterator->peek(0) : $iterator->read(1));
            $iterator->forward();
        }
        $elapsed = (hrtime(true) - $started) / 1e6;
        if ($bytes !== $baselineBytes) {
            throw new RuntimeException('Parser traversal did not read all bytes.');
        }

        printf("UTF-8 parser=%s characters=%d baseline_ms=%.3f iterator_ms=%.3f\n", $mode, $length, $baseline, $elapsed);
    }
}
