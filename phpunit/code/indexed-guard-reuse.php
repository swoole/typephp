<?php

class IndexedGuardRoot
{
    public array $items = [];
}

function indexedGuardTotal(IndexedGuardRoot $root, int $limit): int
{
    $sum = 0;
    for ($i = 0; $i < $limit; $i++) {
        $root->items[$i & 1]->child->data[0] = $i;
        $sum += ($root->items[$i & 1]->child->data[0] ?? 0) + ($root->items[$i & 1]->child->data[1] ?? 0);
        for ($j = 0; $j < $limit; $j++) {
            $sum += $root->items[$i & 1]->child->data[0] ?? 0;
        }
        for ($j = 0; $j < $limit; $j++) {
            $sum += $root->items[$i & 1]->child->data[$j] ?? 0;
        }
        for ($j = 0; $j < $limit; $j++) {
            $sum += $root->items[$i & 1]->child->data[$sum] ?? 0;
        }
    }
    return $sum;
}
