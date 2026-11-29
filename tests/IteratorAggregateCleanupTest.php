<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;
use Componenta\Stdlib\ReverseIterator;

it('preserves the original aggregate resolution exception when an intermediate destructor throws', function (bool $reverse): void {
    $failure = new RuntimeException('Primary aggregate failure.');
    $source = new class($failure) implements IteratorAggregate {
        public function __construct(private readonly Throwable $failure) {}

        public function getIterator(): Traversable
        {
            return new class($this->failure) implements IteratorAggregate {
                public function __construct(private readonly Throwable $failure) {}
                public function getIterator(): Traversable { throw $this->failure; }
                public function __destruct() { throw new LogicException('Secondary aggregate cleanup failure.'); }
            };
        }
    };

    if ($reverse) {
        $iterator = new ReverseIterator($source);
        expect(fn () => $iterator->rewind())->toThrow($failure)
            ->and(fn () => $iterator->rewind())->toThrow($failure);
    } else {
        expect(fn () => new ReplayableIterator($source))->toThrow($failure);
    }
})->with([false, true]);

it('does not report successful traversal if an intermediate destructor fails', function (bool $reverse): void {
    $failure = new RuntimeException('Aggregate cleanup failed.');
    $source = new class($failure) implements IteratorAggregate {
        public function __construct(private readonly Throwable $failure) {}

        public function getIterator(): Traversable
        {
            return new class($this->failure) implements IteratorAggregate {
                public function __construct(private readonly Throwable $failure) {}
                public function getIterator(): Traversable { return new ArrayIterator([1, 2]); }
                public function __destruct() { throw $this->failure; }
            };
        }
    };

    if ($reverse) {
        $iterator = new ReverseIterator($source);
        expect(fn () => $iterator->toArray())->toThrow($failure)
            ->and(fn () => $iterator->toArray())->toThrow($failure);
    } else {
        $iterator = new ReplayableIterator($source);
        expect(fn () => $iterator->toArray())->toThrow($failure)
            ->and(fn () => $iterator->toArray())->toThrow($failure);
    }
})->with([false, true]);
