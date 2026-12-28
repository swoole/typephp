<?php
declare(strict_types=1);

function rowBoundaries(string $case, int $n): int
{
    $rows = [];
    $sets = [[1, 2, 3, 4], [5, 2, 8], [2], [2, 3], [0], [3, 0, 8, 5, 2], [4, -2, 1], [3, 6, 7, 2, 4, 0]];
    $groups = [
        ['id' => 1, 'name' => 0, 'rank' => 3], ['02' => 2, -4 => 1], [0, 1, 0],
        [4 => 5, 8 => null, 'ok' => 1], ['id' => 7], ['x' => null], [7 => 2, 'y' => 1], [1, 0],
    ];
    for ($i = 0; $i < 64; ++$i) {
        $items = $i === 63 ? [30, 40, 20, 5, 2, 8, 3, 1] : $sets[$i % 8];
        $fields = $i === 63 ? ['final' => 1, 1, 1, 1, 1] : $groups[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'items' => $items, 'fields' => $fields, 'meta' => ['fields' => $fields],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? ($i % 7 ? $fields : []) : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copyFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_first($r['fields']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_last($r['fields']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_key_first($r['extra'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyEnd') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_key_last($r['extra'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyFirstKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_first(array_keys($r['fields']));
            }
            $sum += count($out);
        }
    } else if ($case === 'copyLastKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_last(array_keys($r['fields']));
            }
            $sum += count($out);
        }
    } else if ($case === 'copyMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_first(array_keys($r['fields'], 1, true));
            }
            $sum += count($out);
        }
    } else if ($case === 'copyLastMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_last(array_keys($r['fields'], null, true));
            }
            $sum += count($out);
        }
    } else if ($case === 'headList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first($r['items']) ?? 0);
            }
        }
    } else if ($case === 'tailList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last($r['items']) ?? 0);
            }
        }
    } else if ($case === 'headMixed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first($r['fields']) ?? 0);
            }
        }
    } else if ($case === 'tailMixed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last($r['fields']) ?? 0);
            }
        }
    } else if ($case === 'headNested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first($r['meta']['fields']) ?? 0);
            }
        }
    } else if ($case === 'tailNested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last($r['meta']['fields']) ?? 0);
            }
        }
    } else if ($case === 'headOptional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first($r['extra'] ?? []) ?? 0);
            }
        }
    } else if ($case === 'tailOptional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last($r['extra'] ?? []) ?? 0);
            }
        }
    } else if ($case === 'headValue') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first(array_values($r['fields'])) ?? 0);
            }
        }
    } else if ($case === 'tailValue') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last(array_values($r['fields'])) ?? 0);
            }
        }
    } else if ($case === 'headReverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first(array_reverse($r['fields'])) ?? 0);
            }
        }
    } else if ($case === 'tailReverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last(array_reverse($r['items'], true)) ?? 0);
            }
        }
    } else if ($case === 'headSlice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first(array_slice($r['items'], 1, 3)) ?? 0);
            }
        }
    } else if ($case === 'tailSlice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last(array_slice($r['items'], 0, -1)) ?? 0);
            }
        }
    } else if ($case === 'headSparse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_first(array_slice($r['fields'], -2, null, true)) ?? 0);
            }
        }
    } else if ($case === 'tailSparse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_last(array_slice($r['fields'], 0, 2)) ?? 0);
            }
        }
    } else if ($case === 'headByKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += ($r['items'][array_key_first($r['items'])] ?? 0);
            }
        }
    } else if ($case === 'tailByKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += ($r['items'][array_key_last($r['items'])] ?? 0);
            }
        }
    } else if ($case === 'headField') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += ($r['fields'][array_key_first($r['fields'])] ?? 0);
            }
        }
    } else if ($case === 'tailField') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += ($r['fields'][array_key_last($r['fields'])] ?? 0);
            }
        }
    } else if ($case === 'headPath') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += ($r['meta']['fields'][array_key_first($r['meta']['fields'])] ?? 0);
            }
        }
    } else if ($case === 'tailPath') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += ($r['meta']['fields'][array_key_last($r['meta']['fields'])] ?? 0);
            }
        }
    } else if ($case === 'hasHead') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset($r['fields'][array_key_first($r['fields'])]);
            }
        }
    } else if ($case === 'hasTail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset($r['fields'][array_key_last($r['fields'])]);
            }
        }
    } else if ($case === 'hasHeadList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset($r['items'][array_key_first($r['items'])]);
            }
        }
    } else if ($case === 'hasTailList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset($r['items'][array_key_last($r['items'])]);
            }
        }
    } else if ($case === 'hasFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (array_first($r['fields']) !== null);
            }
        }
    } else if ($case === 'hasLast') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (array_last($r['items']) === 2);
            }
        }
    } else if ($case === 'hasDefault') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (array_last($r['extra'] ?? []) === null);
            }
        }
    } else if ($case === 'hasFirstKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (array_key_first($r['extra'] ?? []) === 'id');
            }
        }
    } else if ($case === 'hasLastKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (array_key_last($r['extra'] ?? []) === null);
            }
        }
    } else if ($case === 'hasNested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (array_first($r['meta']['fields']) === 1);
            }
        }
    } else {
        return -1;
    }
    return $sum + crc32(serialize($out));
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'copyFirst', 'copyLast', 'copyStart', 'copyEnd', 'copyFirstKey', 'copyLastKey', 'copyMatch', 'copyLastMatch',
        'headList', 'tailList', 'headMixed', 'tailMixed', 'headNested', 'tailNested', 'headOptional', 'tailOptional',
        'headValue', 'tailValue', 'headReverse', 'tailReverse', 'headSlice', 'tailSlice', 'headSparse', 'tailSparse',
        'headByKey', 'tailByKey', 'headField', 'tailField', 'headPath', 'tailPath', 'hasHead', 'hasTail',
        'hasHeadList', 'hasTailList', 'hasFirst', 'hasLast', 'hasDefault', 'hasFirstKey', 'hasLastKey', 'hasNested',
    ];
    foreach ($cases as $case) {
        rowBoundaries($case, 128);
        $start = hrtime(true);
        $checksum = rowBoundaries($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
