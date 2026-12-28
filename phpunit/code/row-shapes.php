<?php
declare(strict_types=1);

function rowShapes(array $rows, array $keys): array
{
    $out = [];
    foreach ($rows as $result) {
        $out[] = array_chunk($result['list'], 2, true);
        $out[] = array_pad($result['list'] ?? [], 4, 'x');
        $out[] = array_combine($keys, $result['values']);
        $out[] = count(array_pad($result['list'], -3, null));
        $out[] = count(array_chunk($result['list'], 3));
        $out[] = count(array_combine($result['keys'], $result['values']));
        $out[] = isset(array_chunk($result['list'], 3)[1]);
        $out[] = array_pad($result['list'], 4, -1)[3] ?? 0;
        $out[] = array_combine($keys, $result['values'])[7] ?? 0;
    }
    return $out;
}

function ordinaryRowShapes(array $rows, int $size): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_chunk($r['list'], $size);
        $out[] = count(array_chunk($r['list'], 0));
        $out[] = array_pad($r['list'], 3, strlen($r['label']));
        $out[] = array_combine(array_keys($r), $r);
    }
    return $out;
}
