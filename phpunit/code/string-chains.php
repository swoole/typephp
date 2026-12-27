<?php
declare(strict_types=1);

function stringChains(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += strlen(substr(trim($row['name']), -5, -1));
        $sum += (int)str_contains(strtolower(trim($row['name'])), 'ad');
        $sum += (int)(strtoupper(trim($row['name'] ?? '')) !== 'ADMIN');
        $sum += substr_count(trim($row['name']), 'aa');
    }
    return $sum;
}

function nativeChains(array $row): int
{
    $sum = 0;
    for ($i = 0; $i < 5; ++$i) {
        $sum += strlen(ucfirst(trim($row['name'])));
        $sum += (int)(strpos(trim($row['name']), 'a') !== false);
    }
    return $sum;
}

function otherChains(array $rows, string $key, int $offset, string $needle): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += strlen(trim($row['name']));
        $sum += strlen(strtolower(trim($row[$key])));
        $sum += strlen(substr(trim($row['name']), $offset));
        $sum += (int)str_contains(strtolower(trim($row['name'])), 'AD');
        $sum += (int)str_contains(trim($row['name']), $needle);
        $sum += (int)(ucfirst(trim($row['name'])) === 'Admin');
        $sum += substr_count(trim($row['name']), '');
    }
    return $sum;
}
