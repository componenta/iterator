<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Iterator;
use IteratorAggregate;
use IteratorIterator;
use OverflowException;
use RuntimeException;
use SplObjectStorage;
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
     * @param-out SplObjectStorage<IteratorAggregate, null>|null $owners Retained until traversal ends.
     * @return Iterator<TKey, TValue>
     */
    public static function unwrap(Traversable $source, ?SplObjectStorage &$owners): Iterator
    {
        if (!$source instanceof IteratorAggregate) {
            return $source instanceof Iterator ? $source : new IteratorIterator($source);
        }

        $owners = new SplObjectStorage();
        try {
            do {
                if ($owners->offsetExists($source)) {
                    throw new RuntimeException('IteratorAggregate cycle detected');
                }

                if (count($owners) >= self::MAX_AGGREGATE_DEPTH) {
                    throw new OverflowException('Maximum IteratorAggregate depth of 64 exceeded');
                }

                $owners->offsetSet($source, null);
                $source = $source->getIterator();
            } while ($source instanceof IteratorAggregate);

            // Intermediate aggregates can own resources used by the iterator.
            // Transfer ownership of the whole chain to the traversal wrapper.

            return $source instanceof Iterator ? $source : new IteratorIterator($source);
        } catch (\Throwable $failure) {
            // Drop both owners explicitly: otherwise PHP may replace the primary
            // error with an exception from an intermediate aggregate destructor.
            try {
                unset($source);
            } catch (\Throwable) {
            }

            try {
                $owners = null;
            } catch (\Throwable) {
            }

            throw $failure;
        }
    }

    private function __construct() {}
}
