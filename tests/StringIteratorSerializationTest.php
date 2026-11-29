<?php

declare(strict_types=1);

use Componenta\Stdlib\StringIterator;

/** Build the native object format emitted before the byte-offset cache existed. */
function nativeStringIteratorSnapshot(array $properties): string
{
    $class = StringIterator::class;

    return 'O:' . strlen($class) . ':"' . $class . '":' . substr(serialize($properties), 2);
}

it('restores legacy string iterators without serialized optimization fields', function (string $value, string $encoding): void {
    $payload = nativeStringIteratorSnapshot([
        'length' => mb_strlen($value, $encoding),
        'position' => 1,
        'string' => $value,
        "\0" . StringIterator::class . "\0encoding" => $encoding,
    ]);
    $iterator = unserialize($payload, ['allowed_classes' => [StringIterator::class]]);

    expect($iterator)->toBeInstanceOf(StringIterator::class)
        ->and($iterator->position)->toBe(1)
        ->and($iterator->length)->toBe(mb_strlen($value, $encoding))
        ->and($iterator->getEncoding())->toBe($encoding)
        ->and((string) $iterator)->toBe($value)
        ->and($iterator->current())->toBe(mb_substr($value, 1, 1, $encoding))
        ->and($iterator->read(1))->toBe(mb_substr($value, 1, 1, $encoding))
        ->and($iterator->peek(-1))->toBe(mb_substr($value, 0, 1, $encoding));
    $iterator->next();
    expect($iterator->current())->toBe(mb_substr($value, 2, 1, $encoding));
})->with([
    'ascii' => ['abc', 'UTF-8'],
    'multibyte' => ['aβ🙂Z', 'UTF-8'],
    'malformed UTF-8' => ["a\xffz", 'UTF-8'],
    'latin1' => ["a\xe9z", 'ISO-8859-1'],
]);

it('round-trips logical iterator state without persisting derived cache fields', function (int $extra): void {
    $value = 'aβ漢🙂';
    $iterator = new StringIterator($value);
    $iterator->moveTo(2);
    expect($iterator->current())->toBe('漢')
        ->and($iterator->peek(1))->toBe('🙂');

    if ($extra > 0) {
        $iterator->forward(PHP_INT_MAX);
        for ($i = 0; $i < $extra; ++$i) {
            $iterator->next();
        }
    }

    $payload = serialize($iterator);
    expect($payload)->not->toContain('cachedPosition', 'cachedByteOffset', 'validUtf8');
    $copy = unserialize($payload, ['allowed_classes' => [StringIterator::class]]);
    expect($copy->position)->toBe($iterator->position)
        ->and($copy->length)->toBe($iterator->length)
        ->and($copy->current())->toBe($iterator->current())
        ->and($copy->peek(-1))->toBe($iterator->peek(-1))
        ->and($copy->remaining())->toBe($iterator->remaining())
        ->and(iterator_to_array($copy, false))->toBe(mb_str_split($value));
})->with([0, 1, 3]);

it('rebuilds derived data when restoring a snapshot from the previous optimization branch', function (): void {
    $class = StringIterator::class;
    $payload = nativeStringIteratorSnapshot([
        'length' => 999,
        'position' => 2,
        'string' => 'aβ漢🙂',
        "\0{$class}\0encoding" => 'UTF-8',
        "\0{$class}\0validUtf8" => true,
        "\0{$class}\0ascii" => true,
        "\0{$class}\0cachedPosition" => 2,
        "\0{$class}\0cachedByteOffset" => 9999,
    ]);

    $iterator = unserialize($payload, ['allowed_classes' => [$class]]);
    expect($iterator->length)->toBe(4)
        ->and($iterator->current())->toBe('漢')
        ->and($iterator->peek(1))->toBe('🙂')
        ->and($iterator->read(1))->toBe('漢');
});

it('rejects a negative or non-integer restored cursor', function (mixed $position): void {
    $payload = nativeStringIteratorSnapshot([
        'length' => 3,
        'position' => $position,
        'string' => 'abc',
        "\0" . StringIterator::class . "\0encoding" => 'UTF-8',
    ]);
    expect(fn () => unserialize($payload, ['allowed_classes' => [StringIterator::class]]))
        ->toThrow(InvalidArgumentException::class);
})->with([-1, '1', null, 1.0]);
