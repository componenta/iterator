<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;
use Componenta\Stdlib\ReverseIterator;

/** Independent owners must release inner references before outer resources. */
function orderedAggregateSource(stdClass $state, ?Throwable $failure = null): IteratorAggregate
{
    return new class($state, 0, $failure) implements IteratorAggregate {
        public function __construct(
            private readonly stdClass $state,
            private readonly int $depth,
            private readonly ?Throwable $failure,
        ) {}

        public function getIterator(): Traversable
        {
            $this->state->references[$this->depth] = WeakReference::create($this);

            if ($this->depth < 2) {
                return new self($this->state, $this->depth + 1, $this->failure);
            }

            $failure = $this->failure;
            return (static function () use ($failure): Generator {
                yield 1;
                if ($failure !== null) {
                    throw $failure;
                }
                yield 2;
            })();
        }

        public function __destruct()
        {
            $this->state->released[] = $this->depth;
            if ($this->depth > 0 && in_array($this->depth - 1, $this->state->released, true)) {
                throw new LogicException('Outer aggregate was released before its child.');
            }

            if ($this->depth === 2 && $this->state->suspend) {
                Fiber::suspend('inner cleanup');
            }

            if (isset($this->state->errors[$this->depth])) {
                throw $this->state->errors[$this->depth];
            }
        }
    };
}

it('releases aggregate owners from the innermost reference to the root after traversal', function (bool $reverse): void {
    $state = (object) ['released' => [], 'references' => [], 'errors' => [], 'suspend' => false];
    $source = orderedAggregateSource($state);
    $iterator = $reverse ? new ReverseIterator($source) : new ReplayableIterator($source);
    unset($source);

    expect($iterator->toArray())->toBe($reverse ? [1 => 2, 0 => 1] : [1, 2])
        ->and($state->released)->toBe([2, 1, 0]);
    foreach ($state->references as $reference) {
        expect($reference->get())->toBeNull();
    }
})->with([false, true]);

it('releases all owners and keeps the first error when multiple aggregate destructors fail', function (bool $reverse, bool $sourceFails): void {
    $inner = new RuntimeException('Inner cleanup failure.');
    $outer = new LogicException('Outer cleanup failure.');
    $failure = $sourceFails ? new RuntimeException('Primary source failure.') : null;
    $state = (object) ['released' => [], 'references' => [], 'errors' => [2 => $inner, 1 => $outer], 'suspend' => false];
    $source = orderedAggregateSource($state, $failure);
    $iterator = $reverse ? new ReverseIterator($source) : new ReplayableIterator($source);
    unset($source);

    $expected = $failure ?? $inner;
    foreach ([static fn () => $iterator->toArray(), static fn () => $iterator->rewind()] as $read) {
        $caught = null;
        try {
            $read();
        } catch (Throwable $error) {
            $caught = $error;
        }
        expect($caught)->toBe($expected);
    }

    expect($state->released)->toBe([2, 1, 0]);
    foreach ($state->references as $reference) {
        expect($reference->get())->toBeNull();
    }
})->with([false, true])->with([false, true]);

it('releases outer owners when a Fiber is abandoned during inner aggregate cleanup', function (bool $reverse): void {
    $state = (object) ['released' => [], 'references' => [], 'errors' => [], 'suspend' => true];
    $source = orderedAggregateSource($state);
    $iterator = $reverse ? new ReverseIterator($source) : new ReplayableIterator($source);
    unset($source);

    $reader = new Fiber(static fn () => $iterator->toArray());
    expect($reader->start())->toBe('inner cleanup')
        ->and($state->released)->toBe([2]);
    unset($reader);
    gc_collect_cycles();

    expect($state->released)->toBe([2, 1, 0])
        ->and(fn () => $iterator->toArray())->toThrow(LogicException::class, 'read was interrupted');
    foreach ($state->references as $reference) {
        expect($reference->get())->toBeNull();
    }
})->with([false, true]);

it('releases aggregate owners in dependency order when a replay wrapper is discarded', function (bool $started): void {
    $state = (object) ['released' => [], 'references' => [], 'errors' => [], 'suspend' => false];
    $source = orderedAggregateSource($state);
    $iterator = new ReplayableIterator($source);
    unset($source);

    if ($started) {
        expect($iterator->current())->toBe(1);
    }

    expect($state->released)->toBe([]);
    unset($iterator);
    gc_collect_cycles();

    expect($state->released)->toBe([2, 1, 0]);
    foreach ($state->references as $reference) {
        expect($reference->get())->toBeNull();
    }
})->with([false, true]);

