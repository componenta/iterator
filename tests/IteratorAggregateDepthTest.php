<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;

it('resolves at most 64 aggregate layers and never invokes the 65th aggregate', function (int $depth): void {
    $counter = (object) ['calls' => 0];
    $source = new class($depth, $counter) implements IteratorAggregate {
        public function __construct(private int $depth, private stdClass $counter) {}

        public function getIterator(): Traversable
        {
            ++$this->counter->calls;

            if ($this->counter->calls > 65) {
                throw new LogicException('Regression test safety limit');
            }

            return $this->depth === 1
                ? new ArrayIterator(['key' => 'value'])
                : new self($this->depth - 1, $this->counter);
        }
    };

    if ($depth <= 64) {
        expect((new ReplayableIterator($source))->toArray(true))->toBe(['key' => 'value']);
    } else {
        expect(fn () => new ReplayableIterator($source))
            ->toThrow(OverflowException::class, 'Maximum IteratorAggregate depth of 64 exceeded');
    }

    expect($counter->calls)->toBe(min($depth, 64));
})->with([1, 63, 64, 65, 1000]);

it('does not touch an aggregate returned by a chain after the limit', function (): void {
    $counter = (object) ['calls' => 0];
    $source = new class($counter) implements IteratorAggregate {
        public function __construct(private stdClass $counter) {}

        public function getIterator(): Traversable
        {
            if (++$this->counter->calls > 64) {
                throw new LogicException('The unbounded chain was advanced');
            }

            return new self($this->counter);
        }
    };

    expect(fn () => new ReplayableIterator($source))->toThrow(OverflowException::class)
        ->and($counter->calls)->toBe(64);
});
