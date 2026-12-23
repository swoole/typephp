<?php

class IndexOwner
{
    public array $items = [];
    public int $id = 0;

    public static function label(): string
    {
        return static::class;
    }
}

class ChildOwner extends IndexOwner {}

function indexAccess(array $rows, array $options): void
{
    $owner = new IndexOwner();
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $owner->items[1] = $i;
        $sum += $owner->items[1];
        $owner->items[1] = $i;
        $sum += $owner->items[2];
        $options['limit'] ??= $i;
        $sum += $options['limit'];
        $options['other'] ??= $i;
        unset($options['other']);
        $sum += $options['other'];
        $rows[$i]->id = $i;
        $sum += $rows[$i]->id;
        $selected = $i ? new IndexOwner() : new ChildOwner();
        $sum += strlen($selected::label());
        $text = "value:{$rows[0]}!";
    }
}
