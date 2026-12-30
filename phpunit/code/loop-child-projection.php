<?php

class ProjectionSource
{
    public ?ProjectionSource $child = null;
    public array $data = [];
}

function foldEntries(ProjectionSource $source, int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        foreach ($source->data as $k => $v) {
            $source->child->data[$k] = $v;
            $sum += $source->child->data[$k];
        }
        foreach ($source->child->data as $key => $value) {
            $sum += strlen((string) ($source->child->data[$key] ?? '')) + strlen((string) $value);
        }
        foreach (array_chunk($source->data ?? [], 2) as $row) {
            $sum += array_sum($row);
        }
    }
    return $sum;
}

function keepLookups(ProjectionSource $source, int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        foreach ($source->data as $k => $v) {
            $source->child->data[$k] = $v;
            $sum += $source->child->data[$i];
        }
        foreach ($source->child->data as $key => $value) {
            $sum += strlen((string) ($source->data[$key] ?? '')) + strlen((string) $value);
        }
        foreach (array_chunk($source->data ?? [], ++$i) as $row) {
            $sum += array_sum($row);
        }
    }
    return $sum;
}
