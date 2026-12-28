<?php

function copyFields(array $row, int $i, int $j, int $k): array
{
    for ($n = 0; $n < 2; ++$n) {
        $saved = $row[$i];
        $row[$j] = $row[$k];
        $row[$k] = $row[$i];
        $row[$i] = $saved;
    }
    return $row;
}

function buildIndex(array $rows): array
{
    $index = [];
    for ($i = 0; $i < count($rows); ++$i) {
        $index[$rows[$i]['name']] = $rows[$i]['value'];
    }
    return [$index, $i];
}

function sumSlice(array $data, int $i, int $limit): int
{
    $total = 0;
    while ($i < $limit) {
        $total += $data[$i];
        ++$i;
    }
    return $total;
}

function varyingIndices(array $a, array $b, int $i, int $j): array
{
    $sum = 0;
    while ($i < $j) {
        $sum += $a[$j];
        ++$i;
    }
    $index = [];
    for ($k = 0; $k < count($a); ++$k) {
        $index[$a[$k]['name']] = $b[$k]['value'];
    }
    for ($n = 0; $n < 2; ++$n) {
        $v = $a[$i++];
        $a[$j++] = $v;
        $a['key'] = $n;
        $v = $a['other'] ? 1 : 2;
    }
    return [$sum, $index, $a, $v];
}
