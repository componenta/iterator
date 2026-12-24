<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Arrayable\Arrayable;
use Componenta\Stdlib\Internal\IteratorSource;
use LogicException;
use Throwable;
use Traversable;

/**
 * Iterator that traverses a finite iterable in reverse order.
 *
 * @implements \Iterator<mixed, mixed>
 */
final class ReverseIterator implements \Iterator, Arrayable
{
    use IteratorToArray;

    /** @var list<array{mixed, mixed}> */
    private array $entries = [];

    /** @var iterable<mixed, mixed>|null Original iterable (consumed on first rewind). */
    private ?iterable $iterable;

    private int $position = -1;
    private bool $materializing = false;
    private ?Throwable $failure = null;

    /** @param iterable<mixed, mixed> $iterable The iterable to reverse. */
    public function __construct(iterable $iterable)
    {
        $this->iterable = $iterable;
    }

    public function __clone(): void
    {
        if ($this->materializing || $this->iterable instanceof Traversable) {
            throw new LogicException('Cannot clone an active reverse iterator.');
        }
    }

    /** @param iterable<mixed, mixed> $iterable The new iterable. */
    public function withIterable(iterable $iterable): self
    {
        return new self($iterable);
    }

    public function current(): mixed
    {
        return $this->valid()
            ? $this->entries[$this->position][1]
            : null;
    }

    public function next(): void
    {
        $this->assertReadable();
        --$this->position;
    }

    public function key(): mixed
    {
        return $this->valid()
            ? $this->entries[$this->position][0]
            : null;
    }

    public function valid(): bool
    {
        $this->assertReadable();
        return $this->position >= 0;
    }

    public function rewind(): void
    {
        $this->assertReadable();

        if ($this->iterable !== null) {
            $this->materialize();
        }

        $this->position = count($this->entries) - 1;
    }

    private function materialize(): void
    {
        $this->materializing = true;
        $completed = false;
        $entries = [];
        $owners = null;
        try {
            if ($this->iterable instanceof Traversable) {
                // All aggregates in the resolved chain may own resources.
                $iterator = IteratorSource::unwrap($this->iterable, $owners);

                // Match foreach's order, but retain the value explicitly across
                // key(): destroying a temporary value must not hide a key failure.
                for ($iterator->rewind(); $iterator->valid(); $iterator->next()) {
                    $value = $iterator->current();
                    $entries[] = [$iterator->key(), $value];
                }

                unset($iterator);
            } elseif ($this->iterable !== null) {
                foreach ($this->iterable as $key => $value) {
                    $entries[] = [$key, $value];
                }
            }

            // Releasing a user-provided source may execute or suspend its destructor.
            // Do not publish a successful reverse traversal before that finishes.
            $this->iterable = null;
            IteratorSource::releaseOwners($owners);
            $this->entries = $entries;
            $completed = true;
        } catch (Throwable $failure) {
            $this->failure = $failure;
            throw $failure;
        } finally {
            try {
                if (!$completed) {
                    $this->failure ??= new LogicException('Reverse source read was interrupted.');
                    try {
                        unset($iterator);
                    } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
                        // Preserve the source error while releasing the resolved iterator.
                    }
                    $this->releaseFailedSource();
                    try {
                        IteratorSource::releaseOwners($owners);
                    } catch (Throwable) {
                        // Keep the primary source failure.
                    }
                    try {
                        unset($key, $value);
                    } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
                        // Keep releasing the partially collected entries.
                    }
                    try {
                        $entries = [];
                    } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
                        // An entry destructor must not replace the source failure.
                    }
                }
            } finally {
                $this->materializing = false;
            }
        }
    }

    private function releaseFailedSource(): void
    {
        try {
            $this->iterable = null;
        } catch (Throwable) { // @phpstan-ignore catch.neverThrown (Releasing user objects can invoke a throwing destructor.)
            // Preserve the original source failure.
        }
    }

    private function assertReadable(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->materializing) {
            throw new LogicException('Reverse source read is already in progress.');
        }
    }
}
