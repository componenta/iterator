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
        if ($source instanceof IteratorAggregate) {
            $seen = new SplObjectStorage();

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
        }

        return $source instanceof Iterator ? $source : new IteratorIterator($source);
    }

    private function __construct() {}
}
