<?php

class CallbackSource
{
    public ?CallbackSource $child = null;
    public array $data = [];
}

function foldValues(CallbackSource $source, int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        $sum += array_reduce($source->child->data ?? [], fn($acc, $v) => $acc + $v, 3);
        $sum += array_sum(array_filter($source->child->data ?? [], fn($v) => $v <= 2));
        $sum += strlen(implode('::', array_pad($source->child->data ?? [], 6, 'a')));
        $copy = array_replace($source->child->data ?? [], ['x' => 1]);
        $sum += count($copy);
    }
    return $sum;
}

function keepCallbacks(CallbackSource $source, int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        $sum += array_reduce($source->child->data ?? [], fn($acc, $v) => $acc + $acc, 3);
        $sum += array_sum(array_filter($source->child->data ?? [], fn($v) => $v <= $i));
        $sum += strlen(implode('::', array_pad($source->child->data ?? [], 6, strval($i))));
        $copy = array_replace($source->child->data ?? [], ['x' => $i++]);
        $sum += count($copy);
    }
    return $sum;
}
