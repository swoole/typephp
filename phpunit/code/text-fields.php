<?php
declare(strict_types=1);

function fieldText(array $rows, int $index): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += (int)isset($row['s'][$index]);
        $sum += (int)empty($row['s'][-1]);
        $sum += strlen($row['s'][3] ?? 'na');
        $sum += ord($row['s'][0]);
        $sum += count(explode('-', $row['s'], 2));
        $sum += strlen(explode('-', $row['s'], 2)[1] ?? '');
        $sum += strlen(explode('-', $row['s'], 3)[1] ?? '');
        $sum += strcspn($row['s'], 'abc');
        $sum += (int)(strpbrk($row['s'], 'abc') !== false);
    }
    return $sum;
}

function otherText(array $rows, int $index, string $delimiter): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += (int)isset($row['s'][$index++]);
        $sum += (int)empty($row['0'][1]);
        $sum += ord($row['s'][$index++]);
        $sum += count(explode($delimiter, $row['s']));
        $sum += strlen(explode('-', $row['s'], $index)[1] ?? '');
        $sum += strcspn($row['s'], 'abc', 1);
        $sum += (int)(strpbrk($row['s'], '') !== false);
    }
    return $sum;
}
