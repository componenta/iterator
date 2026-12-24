<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Arrayable\Arrayable;
use Componenta\Stdlib\Internal\IteratorSource;
use Countable;
use Generator;
use Iterator;
use LogicException;
use Throwable;
use Traversable;

/**
 * Iterator wrapper that caches traversed elements for replay.
 *
 * Direct Iterator methods retain their traditional single-cursor behavior.
 * Use cursor() whenever independent or interleaved traversal is required.
 * All cursors share the same lazy cache while keeping their positions local.
 *
 * @template TKey
 * @template TValue
 * @implements Iterator<TKey, TValue>
 */
final class ReplayableIterator implements Iterator, Countable, Arrayable
{
    /** @var list<array{TKey, TValue}> */
    private array $cache = [];

    /** @var non-negative-int */
    public int $cacheSize {
        get => count($this->cache);
    }

    public bool $traversed {
        get => !$this->reading && $this->iterable === null && $this->failure === null;
    }

    private(set) int $currentPosition;

    /** @var Iterator<TKey, TValue>|null */
    private ?Iterator $iterable = null;
    /** @var array<int, object>|null */
    private ?array $sourceOwners = null;
    private ?Throwable $failure = null;
    private bool $reading = false;

    /** @param iterable<TKey, TValue> $iterable */
    public function __construct(iterable $iterable)
    {
        $this->currentPosition = 0;

        is_array($iterable)
            ? $this->initializeFromArray($iterable)
            : $this->initializeFromIterator($iterable);
    }

    /**
     * A shallow clone is safe only after the source has been released.
     * Use cursor() for independent traversal while the source is active.
     */
    public function __clone(): void
    {
        if ($this->iterable !== null || $this->reading) {
            throw new LogicException('Cannot clone an active replayable iterator; use cursor() instead.');
        }
    }

    /**
     * Returns an independent lazy cursor over the replayable sequence.
     *
     * Multiple cursors may be consumed in any interleaving order. They share
     * cached source entries but never share a cursor position.
     *
     * @return Generator<TKey, TValue>
     */
    public function cursor(): Generator
    {
        $position = 0;

        while ($this->ensureCached($position)) {
            [$key, $value] = $this->cache[$position];
            yield $key => $value;
            $position++;
        }
    }

    public function count(): int
    {
        $this->traverseFully();

        return $this->cacheSize;
    }

    /** @return TValue|null */
    public function current(): mixed
    {
        $position = $this->currentPosition;
        if (!$this->ensureCached($position)) {
            return null;
        }

        return $this->cache[$position][1];
    }

    /** @return TKey|null */
    public function key(): mixed
    {
        $position = $this->currentPosition;
        if (!$this->ensureCached($position)) {
            return null;
        }

        return $this->cache[$position][0];
    }

    public function next(): void
    {
        $this->assertMovable();
        $position = $this->currentPosition + 1;
        $this->ensureCached($position);
        $this->currentPosition = $position;
    }

    public function valid(): bool
    {
        return $this->ensureCached($this->currentPosition);
    }

    public function rewind(): void
    {
        $this->assertMovable();
        $this->currentPosition = 0;
    }

    /**
     * @param bool $preserveKeys With duplicate keys, later values overwrite earlier ones.
     * Null keys become empty strings when materialized as PHP array keys.
     * @return ($preserveKeys is true ? array<array-key, TValue> : list<TValue>)
     */
    public function toArray(bool $preserveKeys = false): array
    {
        $this->traverseFully();

        if (!$preserveKeys) {
            return array_column($this->cache, 1);
        }

        $result = [];

        foreach ($this->cache as [$key, $value]) {
            // Preserve PHP's offset conversion and errors for non-array keys.
            $result[$key ?? ''] = $value; // @phpstan-ignore offsetAccess.invalidOffset (Native PHP offset semantics are intentional.)
        }

        /** @var array<array-key, TValue> $result */
        return $result;
    }

    /** @param array<TKey, TValue> $array */
    private function initializeFromArray(array $array): void
    {
        foreach ($array as $key => $value) {
            $this->cache[] = [$key, $value];
        }
    }

    /** @param Traversable<TKey, TValue> $iterable */
    private function initializeFromIterator(Traversable $iterable): void
    {
        $owners = null;
        try {
            $iterator = IteratorSource::unwrap($iterable, $owners);
            if (!$iterator instanceof Generator) {
                $iterator->rewind();
            }

            $this->iterable = $iterator;
            $this->sourceOwners = $owners;
        } catch (Throwable $failure) {
            // Rewinding may fail before the source is transferred to the wrapper.
            try {
                unset($iterator);
            } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
            }
            try {
                IteratorSource::releaseOwners($owners);
            } catch (Throwable) {
            }
            throw $failure;
        }
    }

    /**
     * Ensures that an entry at the requested cache position exists if the
     * underlying iterable can still produce it.
     */
    private function ensureCached(int $position): bool
    {
        $this->assertHealthy();

        if ($position < $this->cacheSize) {
            return true;
        }

        if ($this->reading) {
            throw new LogicException('Source read is already in progress.');
        }

        if ($this->iterable === null) {
            return false;
        }

        $this->reading = true;
        $completed = false;
        try {
            do {
                if ($this->cacheSize > 0) {
                    $this->iterable->next();
                }

                if (!$this->iterable->valid()) {
                    $this->iterable = null;
                    IteratorSource::releaseOwners($this->sourceOwners);
                    $completed = true;
                    return false;
                }

                // Keep the key alive across current(): a destructor of a temporary
                // key must not replace a failure thrown while reading the value.
                $key = $this->iterable->key();
                $this->cache[] = [$key, $this->iterable->current()];
            } while ($position >= count($this->cache));

            $completed = true;
            return true;
        } catch (Throwable $failure) {
            $this->failure = $failure;
            throw $failure;
        } finally {
            try {
                if (!$completed) {
                    // A destroyed Fiber can unwind without a catchable exception.
                    $this->failure ??= new LogicException('Source read was interrupted.');
                    try {
                        $this->iterable = null;
                    } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
                        // Cleanup must not replace the primary failure.
                    }
                    try {
                        IteratorSource::releaseOwners($this->sourceOwners);
                    } catch (Throwable) {
                        // Releasing the aggregate must not replace the primary failure.
                    }
                    try {
                        unset($key);
                    } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
                        // The pending record may own a user-defined destructor.
                    }
                }
            } finally {
                $this->reading = false;
            }
        }
    }

    private function traverseFully(): void
    {
        while ($this->ensureCached($this->cacheSize)) {
        }
    }

    /** Manual cursor movement cannot race a pending source operation. */
    private function assertMovable(): void
    {
        $this->assertHealthy();
        if ($this->reading) {
            throw new LogicException('Source read is already in progress.');
        }
    }

    private function assertHealthy(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
