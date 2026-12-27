<?php
declare(strict_types=1);

function rowProjections(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = [$row['id'], $row['meta']['name'], $row['alias'] ?? ''];
        $out[] = ['label' => trim($row['name']), 'key' => $row['id']];
        $out[$row['id']] = [$row['name'], strtolower($row['alias'] ?? '')];
    }
    return $out;
}

function dynamicProjection(array $rows, string $fallback): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = [$row['id'], $row['alias'] ?? strtoupper($fallback)];
        $out[] = [$row['id'], trim($row['name'], 'x')];
        $out[] = [$row['id'], ...$row];
    }
    return $out;
}
