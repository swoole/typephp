<?php
declare(strict_types=1);

function rowArrayViews(string $case, int $n): int
{
    $rows = [];
    $sets = [[1, 2, 3, 4], [5, 2, 8], [2], [2, 3], [], [3, 0, 8, 5, 2], [4, -2, 1], [3, 6, 7, 2, 4, 0]];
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
            $row['extra'] = $i % 5 ? $fields : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copyKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_keys($r['fields']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyValues') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values($r['fields']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_keys($r['fields'], 1, true);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_reverse($r['items']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyKeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_reverse($r['fields'], true);
            }
            $sum += count($out);
        }
    } else if ($case === 'copySlice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_slice($r['items'], 1, 3);
            }
            $sum += count($out);
        }
    } else if ($case === 'copySparse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_slice($r['fields'], 1, null, true);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values($r['extra'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'countReverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_reverse($r['items'])));
            }
        }
    } else if ($case === 'countKeep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_reverse($r['fields'], true)));
            }
        }
    } else if ($case === 'countSlice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_slice($r['fields'], 1, null, true)));
            }
        }
    } else if ($case === 'countDefault') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_slice($r['extra'] ?? [], -2, 1)));
            }
        }
    } else if ($case === 'countMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_keys($r['fields'], 1, true)));
            }
        }
    } else if ($case === 'countNested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_keys($r['meta']['fields'], null, true)));
            }
        }
    } else if ($case === 'readValues') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values($r['fields'])[0] ?? 0);
            }
        }
    } else if ($case === 'readSecond') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values($r['fields'])[1] ?? 0);
            }
        }
    } else if ($case === 'readNested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values($r['meta']['fields'])[0] ?? 0);
            }
        }
    } else if ($case === 'readDefault') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values($r['extra'] ?? [])[1] ?? 0);
            }
        }
    } else if ($case === 'readLast') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_reverse($r['items'])[0] ?? 0);
            }
        }
    } else if ($case === 'readPenultimate') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_reverse($r['items'])[1] ?? 0);
            }
        }
    } else if ($case === 'readMixed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_reverse($r['fields'])[0] ?? 0);
            }
        }
    } else if ($case === 'readNamed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_reverse($r['fields'])['id'] ?? 0);
            }
        }
    } else if ($case === 'readKeep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_reverse($r['fields'], true)[0] ?? 0);
            }
        }
    } else if ($case === 'readIndex') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_keys($r['items'])[1] ?? 0);
            }
        }
    } else if ($case === 'readSlice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_slice($r['items'], 1, 3)[0] ?? 0);
            }
        }
    } else if ($case === 'readTail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_slice($r['items'], -2)[1] ?? 0);
            }
        }
    } else if ($case === 'readCut') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_slice($r['fields'], 0, 2)[0] ?? 0);
            }
        }
    } else if ($case === 'readField') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_slice($r['fields'], 0, 2)['id'] ?? 0);
            }
        }
    } else if ($case === 'readPreserve') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_slice($r['fields'], 1, null, true)[8] ?? 0);
            }
        }
    } else if ($case === 'readOptional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_slice($r['extra'] ?? [], 0, 2)[0] ?? 0);
            }
        }
    } else if ($case === 'hasKeys') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_keys($r['fields'])[1]);
            }
        }
    } else if ($case === 'hasMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_keys($r['fields'], 1, true)[0]);
            }
        }
    } else if ($case === 'hasNull') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_keys($r['fields'], null, true)[0]);
            }
        }
    } else if ($case === 'hasValues') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_values($r['fields'])[1]);
            }
        }
    } else if ($case === 'hasReverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_reverse($r['items'])[2]);
            }
        }
    } else if ($case === 'hasKeep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_reverse($r['fields'], true)[4]);
            }
        }
    } else if ($case === 'hasNamed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_reverse($r['fields'])['name']);
            }
        }
    } else if ($case === 'hasSlice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_slice($r['items'], 1, 3)[1]);
            }
        }
    } else if ($case === 'hasField') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_slice($r['fields'], 1, null, true)['ok']);
            }
        }
    } else if ($case === 'hasMixed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_slice($r['fields'], 0, 2)[0]);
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
        'copyKeys', 'copyValues', 'copyMatch', 'copyReverse', 'copyKeep', 'copySlice', 'copySparse', 'copyDefault',
        'countReverse', 'countKeep', 'countSlice', 'countDefault', 'countMatch', 'countNested', 'readValues', 'readSecond',
        'readNested', 'readDefault', 'readLast', 'readPenultimate', 'readMixed', 'readNamed', 'readKeep', 'readIndex',
        'readSlice', 'readTail', 'readCut', 'readField', 'readPreserve', 'readOptional', 'hasKeys', 'hasMatch',
        'hasNull', 'hasValues', 'hasReverse', 'hasKeep', 'hasNamed', 'hasSlice', 'hasField', 'hasMixed',
    ];
    foreach ($cases as $case) {
        rowArrayViews($case, 128);
        $start = hrtime(true);
        $checksum = rowArrayViews($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
