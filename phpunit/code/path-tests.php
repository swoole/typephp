<?php
declare(strict_types=1);

function pathChecks(array $values, int $pos): int
{
    $row = [];
    $hits = 0;
    foreach ($values as $value) {
        $row = ['path' => $value];
        if (($value[-1] ?? '') === '/') { ++$hits; }
        if (!empty($value[$pos])) { ++$hits; }
        if (isset($row['path'][0])) { ++$hits; }
        if (($row['path'][$pos] ?? '0') !== '0') { ++$hits; }
        if (strcasecmp($value, 'admin') === 0) { ++$hits; }
    }
    return $hits;
}

function pathEffects(array $values, int $pos, string $key): int
{
    $hits = 0;
    foreach ($values as $value) {
        if (($value[$pos++] ?? '') === '/') { ++$hits; }
        if (empty($value[++$pos])) { ++$hits; }
        if (($value[$key][0] ?? '') === '/') { ++$hits; }
        if (($value[0] ?? trim($key)) === '/') { ++$hits; }
        if (strcasecmp(trim($value), trim($key)) === 0) { ++$hits; }
    }
    return $hits;
}
