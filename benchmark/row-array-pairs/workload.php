<?php
declare(strict_types=1);

function rowArrayPairs(string $case, int $n): int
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
            'items' => $items, 'more' => $i === 63 ? [9, 2, 7, 1, 3] : $sets[($i + 5) % 8],
            'patch' => ['id' => $i, 'ok' => null, 4 => 8, -4 => 0], 'fields' => $fields, 'meta' => ['fields' => $fields],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $fields : null;
        }
        $rows[] = $row;
    }
    $allow = ['id' => true, 'name' => true, 'final' => null, '02' => 0, 4 => 1];
    $hidden = ['active' => 1, 'meta' => 1, 'patch' => 1, 'more' => null];
    $sum = 0;
    $out = [];
    if ($case === 'copyCommon') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_key($r['fields'], $r['patch']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyOther') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_key($r['fields'], $r['patch']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyKeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_key($r['fields'], $allow);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_key($r, $hidden);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_key($r['items'], $r['more']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_key($r['items'], $r['more']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_key($r['patch'], $r['fields']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyRow') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_key($r, $allow);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_key($r['meta']['fields'], $r['patch']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyExtra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_key(($r['extra'] ?? []), $allow);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyMerge') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_merge($r['fields'], $r['patch']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyReplace') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_replace($r['fields'], $r['patch']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyAppend') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_merge($r['items'], $r['more']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyUpdate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_replace($r['items'], $r['more']);
            }
            $sum += count($out);
        }
    } else if ($case === 'countCommon') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_key($r['fields'], $r['patch'])));
            }
        }
    } else if ($case === 'countOther') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_key($r['fields'], $r['patch'])));
            }
        }
    } else if ($case === 'countKeep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_key($r['fields'], $allow)));
            }
        }
    } else if ($case === 'countDrop') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_key($r, $hidden)));
            }
        }
    } else if ($case === 'countList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_key($r['items'], $r['more'])));
            }
        }
    } else if ($case === 'countTail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_key($r['items'], $r['more'])));
            }
        }
    } else if ($case === 'countMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_key($r['patch'], $r['fields'])));
            }
        }
    } else if ($case === 'countRow') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_key($r, $allow)));
            }
        }
    } else if ($case === 'countNested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_key($r['meta']['fields'], $r['patch'])));
            }
        }
    } else if ($case === 'countExtra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_key(($r['extra'] ?? []), $allow)));
            }
        }
    } else if ($case === 'countMerge') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_merge($r['fields'], $r['patch'])));
            }
        }
    } else if ($case === 'countReplace') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_replace($r['fields'], $r['patch'])));
            }
        }
    } else if ($case === 'countAppend') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_merge($r['items'], $r['more'])));
            }
        }
    } else if ($case === 'countUpdate') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_replace($r['items'], $r['more'])));
            }
        }
    } else if ($case === 'readCommon') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_intersect_key($r['fields'], $r['patch'])['id'] ?? 0);
            }
        }
    } else if ($case === 'readOther') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_diff_key($r['fields'], $r['patch'])['name'] ?? 0);
            }
        }
    } else if ($case === 'readKeep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_intersect_key($r['fields'], $allow)['id'] ?? 0);
            }
        }
    } else if ($case === 'readList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_intersect_key($r['items'], $r['more'])[1] ?? 0);
            }
        }
    } else if ($case === 'readTail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_diff_key($r['items'], $r['more'])[2] ?? 0);
            }
        }
    } else if ($case === 'readMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_diff_key($r['patch'], $r['fields'])['id'] ?? 0);
            }
        }
    } else if ($case === 'readMerge') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_merge($r['fields'], $r['patch'])['id'] ?? 0);
            }
        }
    } else if ($case === 'readReplace') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_replace($r['fields'], $r['patch'])[4] ?? 0);
            }
        }
    } else if ($case === 'hasCommon') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect_key($r['fields'], $r['patch'])['id']);
            }
        }
    } else if ($case === 'hasOther') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff_key($r['fields'], $r['patch'])['name']);
            }
        }
    } else if ($case === 'hasList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect_key($r['items'], $r['more'])[2]);
            }
        }
    } else if ($case === 'hasTail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff_key($r['items'], $r['more'])[3]);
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
        'copyCommon', 'copyOther', 'copyKeep', 'copyDrop', 'copyList', 'copyTail', 'copyMissing', 'copyRow',
        'copyNested', 'copyExtra', 'copyMerge', 'copyReplace', 'copyAppend', 'copyUpdate', 'countCommon', 'countOther',
        'countKeep', 'countDrop', 'countList', 'countTail', 'countMissing', 'countRow', 'countNested', 'countExtra',
        'countMerge', 'countReplace', 'countAppend', 'countUpdate', 'readCommon', 'readOther', 'readKeep', 'readList',
        'readTail', 'readMissing', 'readMerge', 'readReplace', 'hasCommon', 'hasOther', 'hasList', 'hasTail',
    ];
    foreach ($cases as $case) {
        rowArrayPairs($case, 128);
        $start = hrtime(true);
        $checksum = rowArrayPairs($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
