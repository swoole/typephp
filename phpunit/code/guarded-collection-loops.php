<?php

class ProjectionItem
{
    public int $id = 0;
    public int $quantity = 1;
    public array $items = [2, 4];

    public function read(): array { return $this->items; }

    public function changed(): array
    {
        ++$this->quantity;
        return $this->items;
    }
}

function guardProjections(array $rows, int $bound): int
{
    $row = new ProjectionItem();
    $sum = 0;
    for ($n = 0; $n < $bound; ++$n) {
        $sum += $row->read()[0];
        $sum += $row->changed()[0];
        $sum += $row?->items[0] ?? 1;
        $row->items[$n] = $n;
        unset($row->items[$n]);
        $out = [];
        foreach ($rows as $row) {
            $out[$row->id] = $row->quantity;
        }
        foreach ($rows as $row) {
            if ($row->quantity >= $bound) {
                ++$sum;
            }
        }
        foreach ($rows as $row) {
            if ($row->quantity >= $sum) {
                ++$sum;
            }
        }
    }
    return $sum;
}

function compareLimits(array $rows, int $limit): int
{
    $sum = 0;
    foreach ($rows as $item) {
        $sum += $item;
        if ($item === ($limit + 2)) break;
    }
    foreach ($rows as $item) {
        $sum += $item;
        if ($item === ($sum - 1)) break;
    }
    for ($index = 0; $index < count($rows); ++$index) {
        $sum += $rows[$index];
    }
    return $sum;
}
