<?php

class LookupSource
{
    public array $data = [];
    public ?LookupSource $child = null;
}

function readStableKeys(LookupSource $o, int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        foreach ($o->data as $k => $v) {
            $sum += $o->child->data[$k]['n'] ?? 1;
        }
        foreach ($o->child->data as $key => $value) {
            $o->child->data[$key] = $value + 1;
            $sum += $o->child->data[$key];
        }
        $sum += array_sum(array_diff($o->data ?? [], [2]));
        $sum += strlen(substr(implode(',', $o->data ?? []), 0, 5));
    }
    return $sum;
}

function readChangingKeys(LookupSource $o, int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        foreach ($o->data as $k => $v) {
            $sum += $o->child->data[$v]['n'] ?? 1;
        }
        foreach ($o->child->data as $key => $value) {
            $o->child->data[$key] = $value + $sum;
            $sum += $o->child->data[$key];
        }
        $sum += array_sum(array_diff($o->data ?? [], [$i++]));
        $sum += strlen(substr(implode(',', $o->data ?? []), 0, $i++));
    }
    return $sum;
}
