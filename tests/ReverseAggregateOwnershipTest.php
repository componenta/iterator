<?php

declare(strict_types=1);

use Componenta\Stdlib\ReverseIterator;

/**
 * The aggregate, rather than its iterator, owns a resource used by the iterator.
 * Releasing the aggregate closes that resource, so the root must remain alive
 * until materialization finishes (as it does in native foreach).
 */
function reverseOwnedResourceSource(stdClass $state): IteratorAggregate
{
    return new class($state) implements IteratorAggregate {
        public function __construct(private readonly stdClass $state) {}

        public function getIterator(): Traversable
        {
            return new class($this->state) implements Iterator {
                private int $position = 0;

                public function __construct(private readonly stdClass $state) {}
                private function requireOpen(): void
                {
                    if ($this->state->closed) {
                        throw new RuntimeException('Resource owner released before traversal finished.');
                    }
                }

                public function rewind(): void { $this->requireOpen(); $this->position = 0; }
                public function valid(): bool { $this->requireOpen(); return $this->position < 2; }
                public function current(): int { $this->requireOpen(); return $this->position + 1; }
                public function key(): int { $this->requireOpen(); return $this->position; }
                public function next(): void { $this->requireOpen(); ++$this->position; }
            };
        }

        public function __destruct()
        {
            $this->state->closed = true;
        }
    };
}

it('retains the root aggregate resource owner until reverse materialization has completed', function (): void {
    $state = (object) ['closed' => false];
    $source = reverseOwnedResourceSource($state);
    $reference = WeakReference::create($source);
    $iterator = new ReverseIterator($source);
    unset($source);

    expect($state->closed)->toBeFalse()
        ->and($reference->get())->toBeInstanceOf(IteratorAggregate::class)
        ->and($iterator->toArray())->toBe([1 => 2, 0 => 1])
        ->and($state->closed)->toBeTrue()
        ->and($reference->get())->toBeNull()
        ->and($iterator->toArray())->toBe([1 => 2, 0 => 1]);
});

it('releases both the resolved iterator and the aggregate owner after a reverse source failure', function (): void {
    $state = (object) ['closed' => false, 'iteratorReleased' => false];
    $failure = new RuntimeException('Source traversal failed.');
    $source = new class($state, $failure) implements IteratorAggregate {
        public function __construct(private readonly stdClass $state, private readonly Throwable $failure) {}
        public function getIterator(): Traversable
        {
            return new class($this->state, $this->failure) implements Iterator {
                public function __construct(private readonly stdClass $state, private readonly Throwable $failure) {}
                public function rewind(): void
                {
                    if ($this->state->closed) {
                        throw new LogicException('Aggregate released early.');
                    }
                }
                public function valid(): bool { throw $this->failure; }
                public function current(): mixed { return null; }
                public function key(): mixed { return null; }
                public function next(): void {}
                public function __destruct() { $this->state->iteratorReleased = true; }
            };
        }
        public function __destruct() { $this->state->closed = true; }
    };
    $reference = WeakReference::create($source);
    $iterator = new ReverseIterator($source);
    unset($source);

    expect(fn () => $iterator->rewind())->toThrow($failure)
        ->and($state->iteratorReleased)->toBeTrue()
        ->and($state->closed)->toBeTrue()
        ->and($reference->get())->toBeNull()
        ->and(fn () => $iterator->rewind())->toThrow($failure);
});
