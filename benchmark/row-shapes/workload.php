<?php
declare(strict_types=1);

function rowShapes(string $case, int $n): int
{
    $rows = [];
    $sets = [[1, 2, 3, 4], [5, 2, 8], [2], [2, 3], [], [3, 0, 8, 5, 2], [4, -2, 1], [3, 6, 7, 2, 4, 0]];
    $columns = ['id', 'name', 'rank', 'flags'];
    for ($i = 0; $i < 64; ++$i) {
        $items = $i === 63 ? [30, 40, 20, 5, 2, 8, 3, 1] : $sets[$i % 8];
        $fields = ['id' => $i, 5 => 1, 'name' => 'row', 9 => null];
        $keys = $i % 3 ? $columns : ['02', '7', 7, 'id'];
        $values = [$i, 'name', 3, null];
        $row = [
            'id' => $i + 1, 'items' => $items, 'fields' => $fields,
            'keys' => $keys, 'values' => $values,
            'meta' => ['items' => $items, 'keys' => $keys, 'values' => $values],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $items : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copyChunk') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_chunk($r['items'], 2);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyPage') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_chunk($r['meta']['items'], 3);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyKeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_chunk($r['fields'], 2, true);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyReset') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_chunk($r['fields'], 3, false);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_chunk($r['extra'] ?? [], 4);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyPad') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_pad($r['items'], 4, 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_pad($r['items'], -5, null);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_pad($r['meta']['items'], 3, -1);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_pad($r['extra'] ?? [], 2, '');
            }
            $sum += count($out);
        }
    } else if ($case === 'copyPadKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_pad($r['fields'], 6, false);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyColumns') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_combine($columns, $r['values']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyCombine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_combine($r['keys'], $r['values']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyZip') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_combine($r['meta']['keys'], $r['meta']['values']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyFlip') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_combine($r['items'], $r['items']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_combine($r['keys'], $r['fields']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copyExtra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_combine($r['extra'] ?? [], $r['extra'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'sizeChunk') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_chunk($r['items'], 2)));
            }
        }
    } else if ($case === 'sizePage') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_chunk($r['meta']['items'], 3)));
            }
        }
    } else if ($case === 'sizeKeep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_chunk($r['fields'], 2, true)));
            }
        }
    } else if ($case === 'sizeReset') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_chunk($r['fields'], 3, false)));
            }
        }
    } else if ($case === 'sizeOptional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_chunk($r['extra'] ?? [], 4)));
            }
        }
    } else if ($case === 'sizePad') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_pad($r['items'], 4, 0)));
            }
        }
    } else if ($case === 'sizeLeft') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_pad($r['items'], -5, null)));
            }
        }
    } else if ($case === 'sizeNested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_pad($r['meta']['items'], 3, -1)));
            }
        }
    } else if ($case === 'sizeMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_pad($r['extra'] ?? [], 2, '')));
            }
        }
    } else if ($case === 'sizePadKeys') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_pad($r['fields'], 6, false)));
            }
        }
    } else if ($case === 'sizeColumns') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_combine($columns, $r['values'])));
            }
        }
    } else if ($case === 'sizeCombine') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_combine($r['keys'], $r['values'])));
            }
        }
    } else if ($case === 'sizeZip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_combine($r['meta']['keys'], $r['meta']['values'])));
            }
        }
    } else if ($case === 'sizeFlip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_combine($r['items'], $r['items'])));
            }
        }
    } else if ($case === 'sizeKeys') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_combine($r['keys'], $r['fields'])));
            }
        }
    } else if ($case === 'sizeExtra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_combine($r['extra'] ?? [], $r['extra'] ?? [])));
            }
        }
    } else if ($case === 'hasPage') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_chunk($r['items'], 2)[1]);
            }
        }
    } else if ($case === 'hasLast') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_chunk($r['extra'] ?? [], 3)[0]);
            }
        }
    } else if ($case === 'hasPad') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_pad($r['items'], -4, null)[0]);
            }
        }
    } else if ($case === 'padValue') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_pad($r['items'], 4, -1)[3] ?? 0);
            }
        }
    } else if ($case === 'hasName') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_combine($r['keys'], $r['values'])['name']);
            }
        }
    } else if ($case === 'columnValue') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_combine($columns, $r['values'])['id'] ?? 0);
            }
        }
    } else if ($case === 'rankValue') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_combine($r['keys'], $r['values'])['rank'] ?? -1);
            }
        }
    } else if ($case === 'duplicate') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_combine($r['keys'], $r['values'])[7] ?? 0);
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
        'copyChunk', 'copyPage', 'copyKeep', 'copyReset', 'copyOptional', 'copyPad', 'copyLeft', 'copyNested',
        'copyMissing', 'copyPadKeys', 'copyColumns', 'copyCombine', 'copyZip', 'copyFlip', 'copyKeys', 'copyExtra',
        'sizeChunk', 'sizePage', 'sizeKeep', 'sizeReset', 'sizeOptional', 'sizePad', 'sizeLeft', 'sizeNested',
        'sizeMissing', 'sizePadKeys', 'sizeColumns', 'sizeCombine', 'sizeZip', 'sizeFlip', 'sizeKeys', 'sizeExtra',
        'hasPage', 'hasLast', 'hasPad', 'padValue', 'hasName', 'columnValue', 'rankValue', 'duplicate',
    ];
    foreach ($cases as $case) {
        rowShapes($case, 128);
        $start = hrtime(true);
        $checksum = rowShapes($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
