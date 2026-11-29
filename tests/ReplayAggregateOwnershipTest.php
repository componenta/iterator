<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;

function replayOwnedResourceSource(stdClass $state, ?Throwable $failure = null, ?Throwable $cleanupFailure = null): IteratorAggregate
{
    return new class($state, $failure, $cleanupFailure) implements IteratorAggregate {
        public function __construct(
            private readonly stdClass $state,
            private readonly ?Throwable $failure,
            private readonly ?Throwable $cleanupFailure,
        ) {}

        public function getIterator(): Traversable
        {
            return new class($this->state, $this->failure) implements Iterator {
                private int $position = 0;

                public function __construct(private readonly stdClass $state, private readonly ?Throwable $failure) {}

                private function requireOpen(): void
                {
                    if ($this->state->closed) {
                        throw new RuntimeException('Resource owner released before traversal finished.');
                    }
                }

                public function rewind(): void { $this->requireOpen(); $this->position = 0; }
                public function valid(): bool
                {
                    $this->requireOpen();
                    if ($this->position === 1 && $this->failure !== null) {
                        throw $this->failure;
                    }
                    return $this->position < 2;
                }
                public function current(): int { $this->requireOpen(); return $this->position + 1; }
                public function key(): int { $this->requireOpen(); return $this->position; }
                public function next(): void { $this->requireOpen(); ++$this->position; }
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

it('keeps a replay aggregate owner alive until its lazy iterator is fully consumed', function (): void {
    $state = (object) ['closed' => false, 'iteratorReleased' => false];
    $source = replayOwnedResourceSource($state);
    $reference = WeakReference::create($source);
    $replay = new ReplayableIterator($source);
    unset($source);

    expect($state->closed)->toBeFalse()
        ->and($replay->cacheSize)->toBe(0)
        ->and($replay->current())->toBe(1)
        ->and($state->closed)->toBeFalse()
        ->and($replay->toArray())->toBe([1, 2])
        ->and($replay->traversed)->toBeTrue()
        ->and($state->iteratorReleased)->toBeTrue()
        ->and($state->closed)->toBeTrue()
        ->and($reference->get())->toBeNull()
        ->and($replay->toArray())->toBe([1, 2]);
});

it('releases the replay aggregate after an iteration failure without masking it', function (): void {
    $state = (object) ['closed' => false, 'iteratorReleased' => false];
    $failure = new RuntimeException('Primary replay source failure.');
    $source = replayOwnedResourceSource($state, $failure, new LogicException('Secondary cleanup failure.'));
    $reference = WeakReference::create($source);
    $replay = new ReplayableIterator($source);
    unset($source);

    expect($replay->current())->toBe(1)
        ->and(fn () => $replay->count())->toThrow($failure)
        ->and($state->iteratorReleased)->toBeTrue()
        ->and($state->closed)->toBeTrue()
        ->and($reference->get())->toBeNull()
        ->and($replay->cacheSize)->toBe(1)
        ->and($replay->traversed)->toBeFalse()
        ->and(fn () => $replay->toArray())->toThrow($failure);
});

it('treats aggregate cleanup failure as terminal even after all replay entries have been cached', function (): void {
    $state = (object) ['closed' => false, 'iteratorReleased' => false];
    $failure = new RuntimeException('Replay aggregate cleanup failed.');
    $source = replayOwnedResourceSource($state, cleanupFailure: $failure);
    $replay = new ReplayableIterator($source);
    unset($source);

    expect(fn () => $replay->toArray())->toThrow($failure)
        ->and($replay->cacheSize)->toBe(2)
        ->and($replay->traversed)->toBeFalse()
        ->and($state->closed)->toBeTrue()
        ->and($state->iteratorReleased)->toBeTrue()
        ->and(fn () => $replay->current())->toThrow($failure);
});
