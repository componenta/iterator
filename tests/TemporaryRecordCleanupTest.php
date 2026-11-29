<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;
use Componenta\Stdlib\ReverseIterator;

it('keeps the source error when a temporary replay key throws during cleanup', function (): void {
    $failure = new RuntimeException('Primary current failure.');
    $tracker = (object) ['destroyed' => 0];
    $source = new class($failure, $tracker) implements Iterator {
        public function __construct(private readonly Throwable $failure, private readonly stdClass $tracker) {}
        public function rewind(): void {}
        public function valid(): bool { return true; }
        public function key(): mixed
        {
            return new class($this->tracker) {
                public function __construct(private readonly stdClass $tracker) {}
                public function __destruct()
                {
                    ++$this->tracker->destroyed;
                    throw new LogicException('Secondary key cleanup failure.');
                }
            };
        }
        public function current(): mixed { throw $this->failure; }
        public function next(): void {}
    };
    $iterator = new ReplayableIterator($source);

    foreach ([static fn () => $iterator->current(), static fn () => $iterator->count()] as $read) {
        $caught = null;
        try {
            $read();
        } catch (Throwable $error) {
            $caught = $error;
        }
        expect($caught)->toBe($failure);
    }

    expect($tracker->destroyed)->toBe(1)
        ->and($iterator->cacheSize)->toBe(0)
        ->and($iterator->traversed)->toBeFalse();
});

it('keeps the reverse key failure when temporary and cached values throw during cleanup', function (): void {
    $failure = new RuntimeException('Primary key failure.');
    $tracker = (object) ['destroyed' => []];
    $source = new class($failure, $tracker) implements Iterator {
        private int $position = 0;
        public function __construct(private readonly Throwable $failure, private readonly stdClass $tracker) {}
        public function rewind(): void { $this->position = 0; }
        public function valid(): bool { return $this->position < 2; }
        public function current(): mixed
        {
            return new class($this->tracker, $this->position) {
                public function __construct(private readonly stdClass $tracker, private readonly int $position) {}
                public function __destruct()
                {
                    $this->tracker->destroyed[] = $this->position;
                    throw new LogicException('Secondary value cleanup failure.');
                }
            };
        }
        public function key(): mixed
        {
            return $this->position === 0 ? 0 : throw $this->failure;
        }
        public function next(): void { ++$this->position; }
    };
    $iterator = new ReverseIterator($source);

    foreach ([static fn () => $iterator->rewind(), static fn () => $iterator->toArray()] as $read) {
        $caught = null;
        try {
            $read();
        } catch (Throwable $error) {
            $caught = $error;
        }
        expect($caught)->toBe($failure);
    }

    sort($tracker->destroyed);
    expect($tracker->destroyed)->toBe([0, 1]);
});

it('keeps native foreach method order during reverse materialization', function (): void {
    $trace = (object) ['calls' => []];
    $source = new class($trace) implements Iterator {
        private int $position = 0;
        public function __construct(private readonly stdClass $trace) {}
        public function rewind(): void { $this->trace->calls[] = 'rewind'; $this->position = 0; }
        public function valid(): bool { $this->trace->calls[] = 'valid'; return $this->position < 2; }
        public function current(): int { $this->trace->calls[] = 'current'; return $this->position; }
        public function key(): int { $this->trace->calls[] = 'key'; return $this->position; }
        public function next(): void { $this->trace->calls[] = 'next'; ++$this->position; }
    };
    $expected = iterator_to_array($source);
    $nativeCalls = $trace->calls;
    $trace->calls = [];
    $iterator = new ReverseIterator($source);

    expect($iterator->toArray())->toBe(array_reverse($expected, true))
        ->and($trace->calls)->toBe($nativeCalls);
});
