<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;
use Componenta\Stdlib\ReverseIterator;

/** A freshly created intermediate aggregate owns the terminal iterator's resource. */
function nestedIteratorResourceSource(stdClass $state, ?Throwable $failure = null, ?Throwable $cleanupFailure = null): IteratorAggregate
{
    return new class($state, $failure, $cleanupFailure) implements IteratorAggregate {
        public function __construct(
            private readonly stdClass $state,
            private readonly ?Throwable $failure,
            private readonly ?Throwable $cleanupFailure,
        ) {}

        public function getIterator(): Traversable
        {
            return new class($this->state, $this->failure, $this->cleanupFailure) implements IteratorAggregate {
                public function __construct(
                    private readonly stdClass $state,
                    private readonly ?Throwable $failure,
                    private readonly ?Throwable $cleanupFailure,
                ) {}

                public function getIterator(): Traversable
                {
                    $this->state->owner = WeakReference::create($this);
                    return new class($this->state, $this->failure) implements Iterator {
                        private int $position = 0;
                        public function __construct(private readonly stdClass $state, private readonly ?Throwable $failure) {}
                        public function rewind(): void
                        {
                            $this->requireOpen();
                            if ($this->failure !== null && $this->state->failOnRewind) {
                                throw $this->failure;
                            }
                            $this->position = 0;
                        }
                        public function valid(): bool
                        {
                            $this->requireOpen();
                            if ($this->position === 1 && $this->failure !== null) {
                                throw $this->failure;
                            }
                            return $this->position < 2;
                        }
                        public function current(): int { $this->requireOpen(); return $this->position + 1; }
                        public function key(): int { return $this->position; }
                        public function next(): void { ++$this->position; }
                        private function requireOpen(): void
                        {
                            if ($this->state->closed) {
                                throw new LogicException('Intermediate resource owner released prematurely.');
                            }
                        }
                        public function __destruct() { $this->state->iteratorReleased = true; }
                    };
                }

                public function __destruct()
                {
                    $this->state->closed = true;
                    if ($this->cleanupFailure !== null) {
                        throw $this->cleanupFailure;
                    }
                }
            };
        }
    };
}

it('retains freshly allocated intermediate aggregate resource owners until traversal ends', function (bool $reverse): void {
    $state = (object) ['closed' => false, 'iteratorReleased' => false, 'failOnRewind' => false];
    $source = nestedIteratorResourceSource($state);
    if ($reverse) {
        $iterator = new ReverseIterator($source);
        unset($source);
        expect($iterator->toArray())->toBe([1 => 2, 0 => 1]);
    } else {
        $iterator = new ReplayableIterator($source);
        unset($source);
        expect($state->owner->get())->toBeInstanceOf(IteratorAggregate::class)
            ->and($state->closed)->toBeFalse()
            ->and($iterator->current())->toBe(1)
            ->and($state->closed)->toBeFalse()
            ->and($iterator->toArray())->toBe([1, 2]);
    }

    expect($state->closed)->toBeTrue()
        ->and($state->iteratorReleased)->toBeTrue()
        ->and($state->owner->get())->toBeNull();
})->with([false, true]);

it('preserves the primary exception while releasing the complete aggregate chain', function (bool $reverse, bool $failOnRewind): void {
    $state = (object) ['closed' => false, 'iteratorReleased' => false, 'failOnRewind' => $failOnRewind];
    $failure = new RuntimeException('Primary traversal failure.');
    $source = nestedIteratorResourceSource($state, $failure, new LogicException('Secondary cleanup failure.'));
    if (!$reverse && $failOnRewind) {
        expect(fn () => new ReplayableIterator($source))->toThrow($failure);
    } else {
        $iterator = $reverse ? new ReverseIterator($source) : new ReplayableIterator($source);
        expect(fn () => $iterator->toArray())->toThrow($failure)
            ->and(fn () => $iterator->toArray())->toThrow($failure);
    }

    expect($state->closed)->toBeTrue()
        ->and($state->iteratorReleased)->toBeTrue()
        ->and($state->owner->get())->toBeNull();
})->with([false, true])->with([false, true]);
