<?php
declare(strict_types=1);

function stringMaps(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = ltrim($row['name']);
        $out[$row['id']] = rtrim($row['meta']['name']);
        $out[] = substr($row['meta']['name'], -3, -1);
        $out[] = substr($row['alias'] ?? '', 0, 5);
    }
    return $out;
}

function dynamicMaps(array $rows, int $offset): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = ltrim($row['name'], '0');
        $out[] = rtrim($row['meta']['name'], ' ');
        $out[] = substr($row['meta']['name'], $offset++);
        $out[] = substr($row['alias'] ?? '', strlen($row['name']));
    }
    return $out;
}
