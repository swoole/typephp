<?php

class LoopReadOwner
{
    public int $amount = 0;
    public array $counts = [];
}

function loopReads(array $items, array $map, int $n, string $text): int
{
    $total = 0;
    foreach ($map as $key => $value) {
        $total += $value;
    }
    $owner = new LoopReadOwner();
    foreach ($items as $owner) {
        $total += $owner->amount;
    }
    for ($i = 0; $i < $n; ++$i) {
        $owner->counts['items'] = $i & 3;
        $total += $owner->counts['items'] ?? 0;
        unset($owner->counts['items']);
        $total += $items[$i] ?? 0;
        $total += empty($map[$i ? 'x' : 'y']) ? 1 : 0;
    }
    $total += count($map[0]);
    return $total + strlen(str_repeat($text, $n));
}

function convertPrefix(int $n, string $prefix): array
{
    return [
        hexdec('abc' . dechex($n)),
        hexdec($prefix . dechex($n)),
        hexdec('0x' . dechex($n)),
        octdec('77' . decoct($n)),
        bindec('10' . decbin($n)),
    ];
}
