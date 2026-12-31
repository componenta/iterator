<?php

declare(strict_types=1);

use Componenta\Stdlib\ArrayListReverseIterator;
use Componenta\Stdlib\ReplayableIterator;
use Componenta\Stdlib\ReverseIterator;

it('advances one entry at a time and stops after the first key in reverse', function (string $class): void {
    $iterator = new $class(['first', 'last']);
    $iterator->rewind();

    expect($iterator->key())->toBe(1)
        ->and($iterator->current())->toBe('last');

    $iterator->next();
    expect($iterator->key())->toBe(0)
        ->and($iterator->current())->toBe('first');

    $iterator->next();
    expect($iterator->valid())->toBeFalse()
        ->and($iterator->current())->toBeNull();

    $iterator->rewind();
    expect($iterator->current())->toBe('last');
})->with([ArrayListReverseIterator::class, ReverseIterator::class]);

it('advances a replay cursor without moving the direct iterator past a cached entry', function (): void {
    $source = (static function (): Generator {
        yield 'a' => null;
        yield 'b' => 42;
    })();
    $iterator = new ReplayableIterator($source);
    $iterator->rewind();
    $cursor = $iterator->cursor();

    expect($iterator->valid())->toBeTrue()
        ->and($iterator->key())->toBe('a')
        ->and($iterator->current())->toBeNull()
        ->and($cursor->key())->toBe('a')
        ->and($iterator->cacheSize)->toBe(1);

    $cursor->next();
    expect($cursor->key())->toBe('b')
        ->and($cursor->current())->toBe(42)
        ->and($iterator->cacheSize)->toBe(2)
        ->and($iterator->currentPosition)->toBe(0)
        ->and($iterator->key())->toBe('a');

    $cursor->next();
    expect($cursor->valid())->toBeFalse()
        ->and($iterator->traversed)->toBeTrue();

    $iterator->next();
    expect($iterator->currentPosition)->toBe(1)
        ->and($iterator->key())->toBe('b')
        ->and($iterator->current())->toBe(42);

    $iterator->next();
    expect($iterator->valid())->toBeFalse()
        ->and($iterator->currentPosition)->toBe(2);
});

it('reads an exhausted cursor without emitting diagnostics under strict error handling', function (): void {
    $iterator = new ReplayableIterator(new EmptyIterator());
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        expect($iterator->valid())->toBeFalse()
            ->and($iterator->current())->toBeNull()
            ->and($iterator->key())->toBeNull()
            ->and($iterator->traversed)->toBeTrue()
            ->and($iterator->cacheSize)->toBe(0);
    } finally {
        restore_error_handler();
    }
});
