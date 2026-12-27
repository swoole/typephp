<?php
declare(strict_types=1);

function rowFormats(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = "/{$row['meta']['name']}/{$row['id']}";
        $out[$row['id']] = sprintf('%2$s/%1$04d/%2$s', $row['id'], $row['alias'] ?? '');
    }
    return $out;
}

function dynamicFormats(array $rows, string $key, string $format): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = "item:{$row[$key]}";
        $out[] = sprintf('%s/%s', $row['code'], $row[$key]);
        $out[] = sprintf($format, $row['code'], $row['id']);
        $out[] = sprintf('%s/%.2f', $row['code'], $row['id']);
    }
    return $out;
}
