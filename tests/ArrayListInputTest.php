<?php

declare(strict_types=1);

use Componenta\Stdlib\ArrayListReverseIterator;

it('rejects arrays with non-list keys before traversing them', function (array $items): void {
    expect(fn () => new ArrayListReverseIterator($items))
        ->toThrow(InvalidArgumentException::class, 'ArrayListReverseIterator requires a list array');
})->with([
    'string key' => [['first' => 1]],
    'sparse' => [[0 => 1, 2 => 2]],
    'non-zero start' => [[1 => 1]],
    'wrong order' => [[1 => 1, 0 => 2]],
]);

it('accepts lists containing null and preserves their indexes', function (): void {
    expect(iterator_to_array(new ArrayListReverseIterator([null, false]), true))
        ->toBe([1 => false, 0 => null]);
});
