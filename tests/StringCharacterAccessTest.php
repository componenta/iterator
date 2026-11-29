<?php

declare(strict_types=1);

use Componenta\Stdlib\StringIterator;

it('matches mbstring during sequential and random character access', function (string $value, string $encoding): void {
    $iterator = new StringIterator($value, $encoding);
    $length = mb_strlen($value, $encoding);
    $expected = [];
    for ($position = 0; $position < $length; ++$position) {
        $expected[] = mb_substr($value, $position, 1, $encoding);
    }

    expect(iterator_to_array($iterator, false))->toBe($expected)
        ->and($iterator->count())->toBe($length)
        ->and($iterator->current())->toBeNull();

    if ($length === 0) {
        return;
    }

    $positions = [0, $length - 1, intdiv($length, 2), ...range($length - 1, 0), ...range(0, $length - 1)];
    foreach ($positions as $position) {
        $iterator->moveTo($position);
        expect($iterator->current())->toBe($expected[$position]);
        foreach ([-3, -1, 0, 1, 3, PHP_INT_MIN, PHP_INT_MAX] as $offset) {
            $target = $offset >= -$position && $offset < $length - $position
                ? $position + $offset
                : null;
            expect($iterator->peek($offset))->toBe($target === null ? null : $expected[$target]);
            expect($iterator->key())->toBe($position);
        }
        expect($iterator->current())->toBe($expected[$position]);
        expect($iterator->read(2))->toBe(mb_substr($value, $position, 2, $encoding));
    }

    $iterator->rewind();
    expect(iterator_to_array($iterator, false))->toBe($expected);
})->with([
    'ascii' => ["a\x00b\r\n", 'UTF-8'],
    'mixed UTF-8' => ["Aβ漢🙂e\u{0301}\x00Z", 'UTF-8'],
    'lowercase encoding' => ['αβ🙂', 'utf-8'],
    'malformed UTF-8' => ["a\xff\xc3b\x80z", 'UTF-8'],
    'empty' => ['', 'UTF-8'],
    'latin1' => ["a\xe9\xff", 'ISO-8859-1'],
    'utf16le' => ["a\x00\xe9\x00\x3d\xd8\x42\xde", 'UTF-16LE'],
]);

it('keeps sequential character access correct after arbitrary movement and cloning', function (): void {
    $value = 'aβ漢🙂bcδ界';
    $iterator = new StringIterator($value);
    $iterator->moveTo(3);
    expect($iterator->current())->toBe('🙂');
    $copy = clone $iterator;
    $iterator->backward();
    expect($iterator->current())->toBe('漢');
    $copy->forward();
    expect($copy->current())->toBe('b');
    $iterator->forward(PHP_INT_MAX);
    expect($iterator->position)->toBe(mb_strlen($value))
        ->and($iterator->peek(-1))->toBe('界');
    $iterator->backward(1);
    expect($iterator->current())->toBe('界');
    $iterator->rewind();
    expect(iterator_to_array($iterator, false))->toBe(mb_str_split($value))
        ->and(iterator_to_array($copy->withString('🙂β'), false))->toBe(['🙂', 'β']);
});
