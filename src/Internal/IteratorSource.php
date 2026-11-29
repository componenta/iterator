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
     * @return Iterator<TKey, TValue>
     */
    public static function unwrap(Traversable $source): Iterator
    {
        if (!$source instanceof IteratorAggregate) {
            return $source instanceof Iterator ? $source : new IteratorIterator($source);
        }

        $seen = new SplObjectStorage();
        try {
            do {
                if ($seen->offsetExists($source)) {
                    throw new RuntimeException('IteratorAggregate cycle detected');
                }

                if (count($seen) >= self::MAX_AGGREGATE_DEPTH) {
                    throw new OverflowException('Maximum IteratorAggregate depth of 64 exceeded');
                }

                $seen->offsetSet($source, null);
                $source = $source->getIterator();
            } while ($source instanceof IteratorAggregate);

            // Release intermediate objects before returning the resolved iterator.
            // Their destructors can execute user code, throw, or suspend.
            unset($seen);

            return $source instanceof Iterator ? $source : new IteratorIterator($source);
        } catch (\Throwable $failure) {
            // Drop both owners explicitly: otherwise PHP may replace the primary
            // error with an exception from an intermediate aggregate destructor.
            try {
                unset($source);
            } catch (\Throwable) {
            }

            try {
                unset($seen);
            } catch (\Throwable) {
            }

            throw $failure;
        }
    }

    private function __construct() {}
}
