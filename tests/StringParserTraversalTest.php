<?php

declare(strict_types=1);

use Componenta\Stdlib\StringIterator;

it('supports sequential lookahead and one-character reads without relying on current', function (string $value, string $encoding): void {
    $length = mb_strlen($value, $encoding);
    foreach ([0, 1, -1] as $offset) {
        $iterator = new StringIterator($value, $encoding);
        for ($position = 0; $position <= $length + 2; ++$position) {
            $target = $position + $offset;
            $expected = $target >= 0 && $target < $length
                ? mb_substr($value, $target, 1, $encoding)
                : null;
            expect($iterator->peek($offset))->toBe($expected)
                ->and($iterator->position)->toBe($position);
            $iterator->next();
        }
    }

    $iterator = new StringIterator($value, $encoding);
    for ($position = 0; $position <= $length + 2; ++$position) {
        expect($iterator->read(1))->toBe(mb_substr($value, $position, 1, $encoding))
            ->and($iterator->read(1))->toBe(mb_substr($value, $position, 1, $encoding))
            ->and($iterator->position)->toBe($position);
        $iterator->next();
    }
})->with([
    'mixed UTF-8' => ['Aβ漢🙂aδ界Z', 'UTF-8'],
    'ascii' => ["a\x00b\x7f", 'UTF-8'],
    'empty' => ['', 'UTF-8'],
    'invalid UTF-8' => ["a\xff\xc3b\x80z", 'UTF-8'],
    'latin1' => ["a\xe9\xff", 'ISO-8859-1'],
    'utf16le' => ["a\x00\xe9\x00\x3d\xd8\x42\xde", 'UTF-16LE'],
]);

it('preserves character boundaries when mixed lookahead and lookbehind move the cache in both directions', function (): void {
    $value = "aβ漢🙂\u{0800}\u{10000}\u{007f}Z";
    $characters = mb_str_split($value, 1, 'UTF-8');
    $length = count($characters);
    $iterator = new StringIterator($value);

    foreach ([...range(0, $length - 1), ...range($length - 1, 0), 4, 1, 6, 0] as $position) {
        $iterator->moveTo($position);
        // Distant lookups must not corrupt subsequent local reads.
        foreach ([-1, 1, -1, 0, 1, 3, -3, 0] as $offset) {
            expect($iterator->peek($offset))->toBe($characters[$position + $offset] ?? null)
                ->and($iterator->position)->toBe($position);
        }
        expect($iterator->read(1))->toBe($characters[$position])
            ->and($iterator->current())->toBe($characters[$position])
            ->and($iterator->read(-1))->toBe(mb_substr($value, $position, -1, 'UTF-8'));
    }

    $iterator->moveTo($length - 1)->forward();
    expect($iterator->peek(-1))->toBe($characters[$length - 1])
        ->and($iterator->peek(0))->toBeNull()
        ->and($iterator->read(1))->toBe('')
        ->and($iterator->backward()->current())->toBe($characters[$length - 1]);
});

it('distinguishes the initial cursor from the second character and preserves zero-length reads', function (string $value, string $encoding): void {
    $iterator = new StringIterator($value, $encoding);
    $length = mb_strlen($value, $encoding);
    expect($iterator->isStart())->toBeTrue()
        ->and($iterator->read(0))->toBe('');

    $iterator->next();
    expect($iterator->isStart())->toBeFalse()
        ->and($iterator->read(0))->toBe('')
        ->and($iterator->position)->toBe(1)
        ->and($iterator->current())->toBe($length > 1 ? mb_substr($value, 1, 1, $encoding) : null);

    $iterator->rewind();
    expect($iterator->isStart())->toBeTrue()
        ->and($iterator->read(0))->toBe('');
})->with([
    'empty' => ['', 'UTF-8'],
    'single' => ['🙂', 'UTF-8'],
    'ascii' => ['ab', 'UTF-8'],
    'multibyte' => ['aβ🙂', 'UTF-8'],
    'malformed' => ["a\xff", 'UTF-8'],
    'latin1' => ["a\xe9", 'ISO-8859-1'],
]);
