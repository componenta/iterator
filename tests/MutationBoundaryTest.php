<?php

declare(strict_types=1);

use Componenta\Stdlib\ReplayableIterator;
use Componenta\Stdlib\ReverseIterator;
use Componenta\Stdlib\StringIterator;

it('starts an already advanced generator at its current element including through aggregates', function (bool $aggregate): void {
    $generator = (static function (): Generator {
        yield 'first' => 1;
        yield 'second' => 2;
        yield 'third' => 3;
    })();
    $generator->rewind();
    $generator->next();
    $source = $aggregate
        ? new class($generator) implements IteratorAggregate {
            public function __construct(private readonly Generator $generator) {}
            public function getIterator(): Traversable { return $this->generator; }
        }
        : $generator;

    $iterator = new ReplayableIterator($source);
    expect($iterator->toArray(true))->toBe(['second' => 2, 'third' => 3])
        ->and($iterator->toArray())->toBe([2, 3]);
})->with([false, true]);

it('releases a reverse source when its reading fiber is abandoned', function (): void {
    $source = new class implements Iterator {
        public function rewind(): void {}
        public function valid(): bool { Fiber::suspend('paused'); return false; }
        public function current(): mixed { return null; }
        public function key(): mixed { return null; }
        public function next(): void {}
    };
    $reference = WeakReference::create($source);
    $iterator = new ReverseIterator($source);
    unset($source);

    $reader = new Fiber(static fn () => $iterator->rewind());
    expect($reader->start())->toBe('paused');
    unset($reader);
    gc_collect_cycles();

    expect($reference->get())->toBeNull()
        ->and(fn () => $iterator->rewind())->toThrow(LogicException::class, 'Reverse source read was interrupted');
});

it('traverses all valid UTF-8 leading-byte width boundaries in both directions', function (): void {
    $characters = [
        "\u{0000}", "\u{007f}", "\u{0080}", "\u{07ff}",
        "\u{0800}", "\u{d7ff}", "\u{e000}", "\u{ffff}",
        "\u{10000}", "\u{10ffff}", 'Z',
    ];
    $value = implode('', $characters);
    $iterator = new StringIterator($value);
    expect(mb_check_encoding($value, 'UTF-8'))->toBeTrue()
        ->and(iterator_to_array($iterator, false))->toBe($characters);

    for ($i = count($characters) - 1; $i >= 0; --$i) {
        $iterator->moveTo($i);
        expect($iterator->current())->toBe($characters[$i])
            ->and($iterator->current())->toBe($characters[$i])
            ->and($iterator->peek(0))->toBe($characters[$i])
            ->and($iterator->peek(-1))->toBe($characters[$i - 1] ?? null)
            ->and($iterator->peek(1))->toBe($characters[$i + 1] ?? null)
            ->and($iterator->read(-1))->toBe(mb_substr($value, $i, -1, 'UTF-8'));
    }
    $iterator->rewind();
    expect(iterator_to_array($iterator, false))->toBe($characters);
});
