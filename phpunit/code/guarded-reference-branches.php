<?php

class BranchCounter
{
    public array $values = [];
    public int $count = 0;
}

function incrementKey(array &$values, string $key): void
{
    if (isset($values[$key])) {
        $values[$key] += 2;
    } else {
        $values[$key] = 1;
    }
}

function incrementOther(array &$values, string $key): void
{
    if (isset($values[$key])) {
        $values['other'] += 2;
    } else {
        $values[$key] = 1;
    }
}

function incrementCount(int &$value, int $step): void
{
    $value += $step;
}

function compareBranches(array $data, string $key, int $step): int
{
    $counter = new BranchCounter();
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        incrementKey($counter->values, $key);
        incrementOther($counter->values, $key);
        incrementCount($counter->count, $step);
        incrementCount($counter->count, ++$step);
        $keep = array_filter($data, fn(int $v): bool => $v > ($data[$key] ?? 5));
        $vary = array_filter($data, fn(int $v): bool => $v > ($data[$v] ?? 5));
        $sum += count($keep) + count($vary);
        for ($j = 0; $j < count($data); ++$j) {
            $sum += $data[$i] + $data[$j];
        }
        for ($j = 0; $j < count($data); ++$j) {
            $sum += $data[$sum] + $data[$j];
        }
    }
    return $sum;
}
