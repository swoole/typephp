<?php
declare(strict_types=1);

function sortedRows(array $rows): array
{
    usort($rows, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
    uasort($rows, fn($a, $b) => ($b['score'] <=> $a['score']) ?: strcmp($a['name'], $b['name']));
    uasort($rows, fn($a, $b) => strcasecmp($b['meta']['tag'], $a['meta']['tag']));
    return $rows;
}

function otherComparisons(array $rows, string $key): array
{
    usort($rows, fn($a, $b) => $a[$key] <=> $b[$key]);
    usort($rows, fn($a, $b) => $a['x'] <=> $b['y']);
    uasort($rows, fn($a, $b) => $a['id'] <=> $a['id']);
    usort($rows, fn($a, $b) => $a['id']++ <=> $b['id']);
    usort($rows, fn($a, $b) => $a['id'] - $b['id']);
    usort($rows, fn($a, $b) => $a <=> $b);
    return $rows;
}
