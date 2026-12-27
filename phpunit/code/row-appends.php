<?php
declare(strict_types=1);

function rowAppends(array $rows): string
{
    $out = '';
    foreach ($rows as $row) {
        $out .= '<' . ($row['alias'] ?? '') . '>';
        $out .= "{$row['meta']['name']}:{$row['id']}";
        $out .= trim($row['name']) . '/' . strtolower($row['code']);
        $out .= $row['meta']['name'];
        $out .= trim($row['name']);
        $out .= strtolower($row['name']);
    }
    return $out;
}

function dynamicAppends(array $rows, string $key): string
{
    $out = '';
    foreach ($rows as $row) {
        $out .= '[' . trim($row['name'], 'x') . ']';
        $out .= ($row['alias'] ?? strtoupper($key)) . '/';
        $out .= strtolower($row[$key]) . ':';
    }
    return $out;
}
