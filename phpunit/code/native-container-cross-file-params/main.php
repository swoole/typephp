<?php

function main(): void
{
    $items = std::vector<CrossFileContainerItem>();
    fillCrossFile($items);
    $picked = pickCrossFile($items, []);
    echo $picked->value, "\n";
}
