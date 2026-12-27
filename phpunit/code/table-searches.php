<?php
declare(strict_types=1);

function countMembers(array $rows, array $table): int
{
    $sum = 0;
    foreach ($rows as $v) {
        if (in_array($v, $table, true)) {
            ++$sum;
        }
    }
    foreach ($rows as $v) {
        if (in_array($v, $table)) {
            $sum++;
        }
    }
    return $sum;
}

function searchRows(array $rows, array $table): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += (int) array_key_exists($row['alias'] ?? 'guest', $table);
        $sum += (int) in_array($row['meta']['code'], $table, true);
    }
    return $sum;
}

function computedSearch(array $rows, array $table, bool $strict): void
{
    foreach ($rows as $v) {
        echo in_array($v, $table, $strict);
        echo in_array(trim($v), $table, true);
        echo in_array($v, array_reverse($table), true);
    }
}
