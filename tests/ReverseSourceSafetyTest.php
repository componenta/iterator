<?php

declare(strict_types=1);

use Componenta\Stdlib\ReverseIterator;

it('rethrows the same reverse source failure instead of retrying a consumed source', function (bool $warm): void {
    $failure = new RuntimeException('Reverse source failed.');
    $iterator = new ReverseIterator((static function () use ($failure, $warm): Generator {
        if ($warm) {
            yield 1;
        }
        throw $failure;
    })());

    foreach ([
        static fn () => $iterator->toArray(),
        static fn () => $iterator->rewind(),
        static fn () => $iterator->valid(),
        static fn () => $iterator->current(),
        static fn () => $iterator->key(),
        static fn () => $iterator->next(),
    ] as $read) {
        expect($read)->toThrow($failure);
    }

    expect($iterator->withIterable([1, 2])->toArray())->toBe([1 => 2, 0 => 1]);
})->with([true, false]);

it('rejects active reverse clones but permits clones with independent cached positions', function (): void {
    $iterator = new ReverseIterator((static function (): Generator {
        yield 1;
        yield 2;
    })());

    expect(fn () => clone $iterator)->toThrow(LogicException::class);
    $iterator->rewind();
    $copy = clone $iterator;
    $copy->next();

    expect($iterator->current())->toBe(2)
        ->and($copy->current())->toBe(1)
        ->and($copy->toArray())->toBe([1 => 2, 0 => 1]);

    $array = new ReverseIterator([1, 2]);
    $copy = clone $array;
    expect($copy->toArray())->toBe($array->toArray());
});

it('rejects concurrent reverse materialization without invalidating the first reader', function (): void {
    $iterator = new ReverseIterator((static function (): Generator {
        yield 1;
        Fiber::suspend('paused');
        yield 2;
    })());

    $reader = new Fiber(static fn () => $iterator->toArray());
    expect($reader->start())->toBe('paused');

    try {
        expect(fn () => $iterator->rewind())->toThrow(LogicException::class, 'Reverse source read is already in progress')
            ->and(fn () => $iterator->valid())->toThrow(LogicException::class)
            ->and(fn () => $iterator->next())->toThrow(LogicException::class)
            ->and(fn () => clone $iterator)->toThrow(LogicException::class);
    } finally {
        $reader->resume();
    }

    expect($reader->getReturn())->toBe([1 => 2, 0 => 1])
        ->and($iterator->toArray())->toBe([1 => 2, 0 => 1]);
});

it('marks abandoned reverse materialization as failed', function (): void {
    $iterator = new ReverseIterator((static function (): Generator {
        yield 1;
        Fiber::suspend('paused');
        yield 2;
    })());

    $reader = new Fiber(static fn () => $iterator->toArray());
    expect($reader->start())->toBe('paused');
    unset($reader);
    gc_collect_cycles();

    expect(fn () => $iterator->rewind())->toThrow(LogicException::class, 'Reverse source read was interrupted')
        ->and(fn () => $iterator->toArray())->toThrow(LogicException::class);
});

it('uses the same depth and cycle checks for reverse aggregate sources', function (bool $cycle): void {
    $counter = (object) ['calls' => 0];
    $source = new class($counter, $cycle) implements IteratorAggregate {
        public function __construct(private stdClass $counter, private bool $cycle) {}

        public function getIterator(): Traversable
        {
            if (++$this->counter->calls > 65) {
                throw new LogicException('Regression test safety limit');
            }
            return $this->cycle ? $this : new self($this->counter, false);
        }
    };

    $iterator = new ReverseIterator($source);
    expect(fn () => $iterator->rewind())
        ->toThrow($cycle ? RuntimeException::class : OverflowException::class)
        ->and($counter->calls)->toBe($cycle ? 1 : 64);
})->with([true, false]);

it('keeps the primary failure when reverse source cleanup also throws', function (): void {
    $failure = new RuntimeException('Primary reverse failure.');
    $iterator = new ReverseIterator(new class($failure) implements Iterator {
        public function __construct(private readonly Throwable $failure) {}
        public function rewind(): void {}
        public function valid(): bool { throw $this->failure; }
        public function key(): mixed { return null; }
        public function current(): mixed { return null; }
        public function next(): void {}
        public function __destruct() { throw new RuntimeException('Secondary cleanup failure.'); }
    });

    expect(fn () => $iterator->toArray())->toThrow($failure)
        ->and(fn () => $iterator->toArray())->toThrow($failure);
});
