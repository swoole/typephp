<?php

function fillCrossFile(std::vector<CrossFileContainerItem> $items): void
{
    $item = new CrossFileContainerItem();
    $item->value = 7;
    $items[] = $item;
}

function pickCrossFile(std::vector<CrossFileContainerItem> $items, array $payload): ?CrossFileContainerItem
{
    return count($items) > 0 ? $items[0] : null;
}

function pickCrossFileMap(std::map<string, CrossFileContainerItem> $items, array $payload): ?CrossFileContainerItem
{
    return isset($items['first']) ? $items['first'] : null;
}

function pickCrossFileFixed(std::array<CrossFileContainerItem, 2> $items, array $payload): ?CrossFileContainerItem
{
    return isset($items[0]) ? $items[0] : null;
}
