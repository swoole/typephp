<?php

class LookupLimits
{
    public int $min = 2;
    public array $fields = ['a' => 1];
}

function readStaticTable(string $key): int
{
    static $table = ['a' => 3];
    return $table[$key] ?? 8;
}

function changeStaticTable(string $key): int
{
    static $table = ['a' => 3];
    ++$table['a'];
    return $table[$key] ?? 8;
}

function lookupPaths(array $input, int $limit, string $key): int
{
    $limits = new LookupLimits();
    $total = 0;
    for ($i = 0; $i < $limit; ++$i) {
        $total += ($limits->fields[$key] ?? 1) * 4 + ($input[$key] ?? 2);
        $total += readStaticTable($key);
        $total += changeStaticTable($key);
        $selected = array_filter($input, function (int $v) use ($limits): bool {
            return $v >= $limits->min;
        });
        $more = array_filter($input, function (int $v) use ($limits): bool {
            return $v >= ++$limits->min;
        });
        $total += count($selected) + count($more);
        foreach ($input as $k => $value) {
            if ($value < 0) {
                unset($input[$k]);
            }
        }
        foreach ($input as $k => $value) {
            if ($value < 0) {
                unset($input[$key]);
            }
        }
    }
    return $total;
}
