<?php

function generateRange(int $n): iterable
{
    for ($i = 0; $i < $n; $i++) {
        if ($i) {
            yield $i;
        }
        yield $i => $n;
    }
}

function generatePairs(array $items): iterable
{
    foreach ($items as $k => $v) {
        yield $k => $v;
    }
}

function receiveValue(): iterable
{
    $v = yield 1;
    yield $v;
}

function delegate(array $items): iterable
{
    yield from $items;
}

function keepCleanup(): iterable
{
    try {
        yield 1;
    } finally {
        echo "cleanup";
    }
}

function callDuringIteration(): iterable
{
    yield strlen('abc');
}

function unknownIterable($items): iterable
{
    foreach ($items as $item) {
        yield $item;
    }
}

class GeneratorExample
{
    public function values(): iterable
    {
        yield 1;
    }
}
