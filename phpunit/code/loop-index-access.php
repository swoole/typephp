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

class IndexGroup
{
    public ?IndexOwner $owner = null;
}

function updateIndexes(array $rows, string $key, IndexGroup $group, IndexOwner $owner): void
{
    for ($i = 0; $i < 4; ++$i) {
        if (isset($group->owner->items[$key])) {
            $owner->items[$key] += $i;
        }
        $owner->items[$key] ??= $i;
        $owner->items[] = $i;
        array_pop($owner->items);
        foreach ($rows as &$row) {
            $row['count'] -= $i;
        }
        unset($row);

        // Both calls may have side effects. Neither may be evaluated speculatively.
        $owner->items[$key] += random_int(1, 3);
        foreach ($rows as &$value) {
            $value['count'] -= random_int(1, 3);
        }
        unset($value);
    }
}

function indexedCounters(array $items, int $key, int $other): int
{
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $sum += ++$items[$key] + $items[$other]--;
        // The key changes between reads. It cannot be probed ahead of time.
        $sum += ++$items[$key++] + $items[$key]--;
    }
    return $sum;
}

function adjustCounter(array &$items, string $key, int $amount): void
{
    $items[$key] = ($items[$key] ?? 1) + $amount;
    $items[$key] = ($items['another'] ?? 1) + $amount;
}
