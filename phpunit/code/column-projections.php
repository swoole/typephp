<?php
declare(strict_types=1);

function columnProjections(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = [$row[0], $row[1], $row[3][0], $row[4] ?? ''];
        $out[] = ['label' => trim($row[2]), 'key' => $row[0]];
    }
    return $out;
}

function indexedProjection(array $rows, int $index): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = [$row[0], $row[$index++]];
        $out[] = [$row[1], $row[2] ?? $index++];
    }
    return $out;
}
