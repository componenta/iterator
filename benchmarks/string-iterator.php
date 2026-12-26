<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Componenta\Stdlib\StringIterator;

$pattern = ['A', 'β', '漢', '🙂'];
$verifyEnd = static function (StringIterator $iterator, int $seen, int $expected): void {
    if ($iterator->valid() || $seen !== $expected) {
        throw new RuntimeException('Unexpected character count or final cursor state.');
    }
};

foreach ([5000, 10000, 20000] as $length) {
    $value = str_repeat('Aβ漢🙂', intdiv($length, 4));
    $iterator = new StringIterator($value);
    $seen = 0;
    foreach ($iterator as $index => $character) {
        $expected = $pattern[$seen % 4];
        if ($index !== $seen || $character !== $expected || mb_substr($value, $seen, 1, 'UTF-8') !== $expected) {
            throw new RuntimeException("Unexpected character at position $seen.");
        }
        ++$seen;
    }
    $verifyEnd($iterator, $seen, $length);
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
        for ($i = 0; $i < $length; ++$i) {
            $character = $mode === 'peek' ? $iterator->peek(0) : $iterator->read(1);
            if ($iterator->key() !== $i || $character !== $pattern[$i % 4]) {
                throw new RuntimeException("Unexpected $mode result at position $i.");
            }
            $iterator->forward();
        }
        $verifyEnd($iterator, $i, $length);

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
