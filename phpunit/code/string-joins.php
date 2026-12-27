<?php
declare(strict_types=1);

function rowJoins(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = 'user:' . $row['id'];
        $out[$row['id']] = trim($row['meta']['name']) . '-' . $row['id'];
        $out[] = ($row['alias'] ?? '') . ':' . strtolower($row['code']);
    }
    return $out;
}

function dynamicJoins(array $rows, string $key): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = 'tag:' . strtolower($row[$key]);
        $out[] = 'name:' . trim($row['name'], 'x');
        $out[] = 'alias:' . ($row['alias'] ?? strtoupper($key));
    }
    return $out;
}
