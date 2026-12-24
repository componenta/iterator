<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Iterator;
use IteratorAggregate;
use IteratorIterator;
use OverflowException;
use RuntimeException;
use Throwable;
use Traversable;

/** @internal */
final class IteratorSource
{
    private const int MAX_AGGREGATE_DEPTH = 64;

    /**
     * Resolve aggregates without recursion or unbounded chains of fresh objects.
     *
     * @template TKey
     * @template TValue
     * @param Traversable<TKey, TValue> $source
     * @param array<int, object>|null $owners
     * @param-out array<int, object>|null $owners Retained until traversal ends.
     * @return Iterator<TKey, TValue>
     */
    public static function unwrap(Traversable $source, ?array &$owners): Iterator
    {
        if (!$source instanceof IteratorAggregate) {
            return $source instanceof Iterator ? $source : new IteratorIterator($source);
        }

        $owners = [];
        try {
            do {
                $id = spl_object_id($source);
                if (isset($owners[$id])) {
                    throw new RuntimeException('IteratorAggregate cycle detected');
                }

                if (count($owners) >= self::MAX_AGGREGATE_DEPTH) {
                    throw new OverflowException('Maximum IteratorAggregate depth of 64 exceeded');
                }

                // Keep the storage itself in release order, including when
                // an unconsumed replay wrapper is simply discarded.
                $owners = [$id => $source] + $owners;
                $source = $source->getIterator();
            } while ($source instanceof IteratorAggregate);

            // Intermediate aggregates can own resources used by the iterator.
            // Transfer ownership of the whole chain to the traversal wrapper.

            return $source instanceof Iterator ? $source : new IteratorIterator($source);
        } catch (Throwable $failure) {
            // Drop both owners explicitly: otherwise PHP may replace the primary
            // error with an exception from an intermediate aggregate destructor.
            try {
                unset($source);
            } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
            }

            try {
                self::releaseOwners($owners);
            } catch (Throwable) {
            }

            throw $failure;
        }
    }

    /**
     * Release our references from the innermost aggregate to the root. Other
     * references held by callers may extend the actual object's lifetime.
     *
     * @param array<int, object>|null $owners
     * @param-out null $owners
     */
    public static function releaseOwners(?array &$owners): void
    {
        if ($owners === null) {
            return;
        }

        $remaining = $owners;
        $owners = null;
        $failure = null;
        try {
            self::drainOwners($remaining, $failure);
        } finally {
            // A Fiber may be destroyed inside a suspending destructor. Release
            // the remaining references even when control unwinds without catch.
            self::drainOwners($remaining, $failure);
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param array<int, object> $owners */
    private static function drainOwners(array &$owners, ?Throwable &$failure): void
    {
        while ($owners !== []) {
            try {
                array_shift($owners);
            } catch (Throwable $error) {
                // Continue releasing outer owners and retain the first error.
                $failure ??= $error;
            }
        }
    }

    private function __construct() {}
}
