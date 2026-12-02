<?php

function emptyArrayResult(): array { return []; }
function lateArrayLocal(bool $run, int $value): int
{
    if (!$run) { return 0; }
    $rows = [$value, $value + 1];
    return count($rows);
}
function writeEmptyLocal(int $value): array
{
    $rows = [];
    $rows[] = $value;
    return $rows;
}
