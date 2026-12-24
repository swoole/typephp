<?php

#[Native]
final class NullInitAssignItem
{
    public int $value = 1;
}

function null_init_assign_pick(std::vector<NullInitAssignItem> $items, int $target): ?NullInitAssignItem
{
    $found = null;
    foreach ($items as $candidate) {
        if ($candidate->value === $target) {
            $found = $candidate;
            break;
        }
    }
    return $found;
}

function main(): void
{
    $items = std::vector<NullInitAssignItem>();
    $item = new NullInitAssignItem();
    $items[] = $item;
    echo null_init_assign_pick($items, 1)?->value ?? -1, "\n";
}
