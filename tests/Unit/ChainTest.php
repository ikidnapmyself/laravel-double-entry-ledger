<?php

use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;

it('hashes the same content the same way whatever the key order', function () {
    $a = Chain::hash(Chain::GENESIS, ['b' => 1, 'a' => ['y' => 2, 'x' => [3, 4]]]);
    $b = Chain::hash(Chain::GENESIS, ['a' => ['x' => [3, 4], 'y' => 2], 'b' => 1]);

    expect($a)->toBe($b)->toHaveLength(64);
});

it('links each hash to the previous one', function () {
    $first = Chain::hash(Chain::GENESIS, ['seq' => 1]);

    expect(Chain::hash($first, ['seq' => 2]))->not->toBe(Chain::hash(Chain::GENESIS, ['seq' => 2]));
});

it('keeps list order', function () {
    expect(Chain::hash(Chain::GENESIS, ['e' => [1, 2]]))->not->toBe(Chain::hash(Chain::GENESIS, ['e' => [2, 1]]));
});
