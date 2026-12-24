<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use InvalidArgumentException;
use Iterator;

/**
 * @template T
 * @implements Iterator<int, T>
 */
final class ArrayListReverseIterator implements Iterator
{
    private int $lastIndex;

    private int $currentIndex;

    /**
     * @param array<array-key, T> $items Must be a list.
     */
    public function __construct(
        private readonly array $items
    ) {
        if (!array_is_list($items)) {
            throw new InvalidArgumentException('ArrayListReverseIterator requires a list array.');
        }

        $this->lastIndex = count($items) - 1;
        $this->currentIndex = $this->lastIndex;
    }

    /** @return T|null */
    public function current(): mixed
    {
        return $this->valid()
            ? $this->items[$this->currentIndex]
            : null;
    }

    public function next(): void
    {
        --$this->currentIndex;
    }

    public function key(): int
    {
        return $this->currentIndex;
    }

    public function valid(): bool
    {
        return $this->currentIndex >= 0;
    }

    public function rewind(): void
    {
        $this->currentIndex = $this->lastIndex;
    }
}
