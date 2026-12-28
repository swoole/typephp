<?php

declare(strict_types=1);

function regexFields(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += preg_match('/^([A-Z]+)$/', $row['code'], $matches);
        if (preg_match('/^(?<word>.+)$/', $row['meta']['name'] ?? '', $matches)) {
            $sum += strlen($matches[1]) + strlen($matches['word']);
        }
        if (preg_match('/^id/', $row[0], $matches)) {
            ++$sum;
        }
    }
    return $sum;
}

function indirectRegexFields(array $rows, string $pattern, string $field): void
{
    foreach ($rows as $row) {
        preg_match($pattern, $row['name'], $matches);
        preg_match('/^x/', $row[$field], $matches);
        preg_match('/^x/', $row['name'], $matches, PREG_OFFSET_CAPTURE);
        preg_match('/^x/', trim($row['name']), $matches);
    }
}
