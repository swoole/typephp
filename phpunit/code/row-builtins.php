<?php
namespace {
    function rowProbes(array $rows): int
    {
        $sum = 0;
        foreach ($rows as $row) {
            $sum += count(array_filter($row));
            $sum += count(array_slice($row, 1, -1));
            $sum += count($row + ['extra' => 1]);
            $sum += (int)array_is_list($row);
            $sum += array_product($row);
            $sum += array_sum(array_map('abs', $row));
            $sum += (int)in_array(3, $row, true);
            $sum += (int)(array_search('3', $row, true) !== false);
            $sum += strlen(array_keys($row)[1]);
            $sum += max(min($row['a'], 6), 0);
            $sum += abs($row['a'] - $row['b']);
        }
        return $sum;
    }

    function sideEffect(): int { return 1; }

    function normalRowCalls(array $rows, mixed $other): int
    {
        $sum = 0;
        foreach ($rows as $row) {
            $sum += count(array_slice($row, sideEffect()));
            $sum += count($row + ['extra' => sideEffect()]);
            $sum += count(array_merge($row, ['1' => 3]));
            $sum += (int)in_array('3', $row);
            $sum += (int)(array_search('3', $row, true) === 0);
            $sum += strlen(array_keys($row)[sideEffect()]);
            $sum += max($row['a'], sideEffect());
            $sum += abs($row['a'] - $other['b']);
        }
        return $sum;
    }
}

namespace RowOverride {
    function array_slice(array $row, int $start): array { return $row; }
    function max(int $a, int $b): int { return $a; }
    function check(array $rows): int
    {
        $sum = 0;
        foreach ($rows as $row) {
            $sum += count(array_slice($row, 1));
            $sum += max(1, $row['x']);
        }
        return $sum;
    }
}
