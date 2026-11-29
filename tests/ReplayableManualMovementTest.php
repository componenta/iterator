<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;

it('rejects manual cursor mutations during suspended next without changing the cached position', function (): void {
    $iterator = new ReplayableIterator((static function (): Generator {
        yield 'a' => 1;
        yield 'b' => 2;
        Fiber::suspend('pending');
        yield 'c' => 3;
    })());
    $iterator->next();
    $reader = new Fiber(static fn () => $iterator->next());

    expect($reader->start())->toBe('pending');
    try {
        expect(fn () => $iterator->rewind())->toThrow(LogicException::class, 'Source read is already in progress')
            ->and(fn () => $iterator->next())->toThrow(LogicException::class, 'Source read is already in progress')
            ->and($iterator->currentPosition)->toBe(1)
            ->and($iterator->key())->toBe('b')
            ->and($iterator->current())->toBe(2);
        $cursor = $iterator->cursor();
        expect($cursor->current())->toBe(1);
        $cursor->next();
        expect($cursor->current())->toBe(2);
    } finally {
        $reader->resume();
    }

    expect($iterator->currentPosition)->toBe(2)
        ->and($iterator->key())->toBe('c')
        ->and($iterator->current())->toBe(3)
        ->and($iterator->toArray())->toBe([1, 2, 3]);
    $iterator->rewind();
    expect($iterator->current())->toBe(1);
});

it('allows cached reads but rejects even cached manual movement while the source is busy', function (): void {
    $iterator = new ReplayableIterator((static function (): Generator {
        yield 1;
        yield 2;
        Fiber::suspend('pending');
        yield 3;
    })());
    $cursor = $iterator->cursor();
    $cursor->current();
    $cursor->next();
    $reader = new Fiber(static fn () => $cursor->next());

    expect($reader->start())->toBe('pending');
    try {
        expect($iterator->current())->toBe(1)
            ->and(fn () => $iterator->next())->toThrow(LogicException::class, 'Source read is already in progress')
            ->and(fn () => $iterator->rewind())->toThrow(LogicException::class, 'Source read is already in progress')
            ->and($iterator->currentPosition)->toBe(0);
    } finally {
        $reader->resume();
    }

    $iterator->next();
    expect($iterator->current())->toBe(2)
        ->and($cursor->current())->toBe(3)
        ->and($iterator->toArray())->toBe([1, 2, 3]);
});
