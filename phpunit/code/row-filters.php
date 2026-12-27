<?php
declare(strict_types=1);

function filterRows(array $rows): int
{
    $hits = 0;
    foreach ($rows as $row) {
        if (($row['num'] ?? '') == '1') { ++$hits; }
        if ($row['left'] !== $row['right']) { ++$hits; }
        if (in_array($row['meta']['role'] ?? '', ['admin', 'editor'], true)) { ++$hits; }
    }
    return $hits;
}

function filterDynamic(array $rows, string $field, string $label): int
{
    $hits = 0;
    foreach ($rows as $row) {
        if (($row[$field] ?? '') === 'admin') { ++$hits; }
        if (($row['role'] ?? strtolower($label)) === 'admin') { ++$hits; }
        if (in_array($row['role'] ?? '', [$label, 'editor'], true)) { ++$hits; }
        if (in_array($row['role'] ?? '', ['admin', 'editor'], false)) { ++$hits; }
        if (in_array($row['role'] ?? '', [$field => 'admin', 'editor'], true)) { ++$hits; }
    }
    return $hits;
}
