<?php
declare(strict_types=1);

function rowColumns(string $case, int $n): int
{
    $rows = [];
    $codes = ['a', '2', '02', 'b', 'a', 'c'];
    for ($i = 0; $i < 64; ++$i) {
        $items = [];
        $cells = [];
        for ($j = 0; $j < 2 + $i % 5; ++$j) {
            $id = ($i + $j) % 4;
            $amount = 1 + ($i + $j) % 9;
            $item = ['code' => $codes[$j], 'amount' => $amount];
            if (($i + $j) % 7) {
                $item['qty'] = $i % 5 ? $amount : null;
            }
            if ($i % 6 || $j) {
                $item['id'] = $id;
            }
            $items[] = $item;
            $cells[] = [$id, $amount];
        }
        $row = ['items' => $items, 'cells' => $cells, 'meta' => ['items' => $items]];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? ($i % 7 ? $items : []) : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copy_qty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['items'], 'qty');
            }
            $sum += count($out);
        }
    } else if ($case === 'count_qty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['items'], 'qty')));
            }
        }
    } else if ($case === 'read_qty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['items'], 'qty')[0] ?? 0);
            }
        }
    } else if ($case === 'has_qty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['items'], 'qty')[0]);
            }
        }
    } else if ($case === 'copy_id') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['items'], 'id');
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_byid') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['items'], 'qty', 'id');
            }
            $sum += count($out);
        }
    } else if ($case === 'count_byid') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['items'], 'qty', 'id')));
            }
        }
    } else if ($case === 'read_byid') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['items'], 'qty', 'id')[3] ?? 0);
            }
        }
    } else if ($case === 'has_byid') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['items'], 'qty', 'id')[3]);
            }
        }
    } else if ($case === 'copy_code') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['items'], 'qty', 'code');
            }
            $sum += count($out);
        }
    } else if ($case === 'count_code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['items'], 'qty', 'code')));
            }
        }
    } else if ($case === 'read_code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['items'], 'qty', 'code')['a'] ?? 0);
            }
        }
    } else if ($case === 'has_code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['items'], 'qty', 'code')['a']);
            }
        }
    } else if ($case === 'copy_records') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['items'], null, 'id');
            }
            $sum += count($out);
        }
    } else if ($case === 'count_records') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['items'], null, 'id')));
            }
        }
    } else if ($case === 'read_records') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['items'], null, 'id')[2]['amount'] ?? 0);
            }
        }
    } else if ($case === 'has_records') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['items'], null, 'id')[2]['amount']);
            }
        }
    } else if ($case === 'copy_names') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['items'], null, 'code');
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_cell') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['cells'], 1);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_cell') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['cells'], 1)));
            }
        }
    } else if ($case === 'sum_cell') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_sum(array_column($r['cells'], 1)));
            }
        }
    } else if ($case === 'read_cell') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['cells'], 1)[0] ?? 0);
            }
        }
    } else if ($case === 'has_cell') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['cells'], 1)[0]);
            }
        }
    } else if ($case === 'copy_keyed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['cells'], 1, 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_keyed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['cells'], 1, 0)));
            }
        }
    } else if ($case === 'sum_keyed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_sum(array_column($r['cells'], 1, 0)));
            }
        }
    } else if ($case === 'read_keyed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['cells'], 1, 0)[2] ?? 0);
            }
        }
    } else if ($case === 'has_keyed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['cells'], 1, 0)[2]);
            }
        }
    } else if ($case === 'copy_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['meta']['items'], 'amount');
            }
            $sum += count($out);
        }
    } else if ($case === 'count_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['meta']['items'], 'amount')));
            }
        }
    } else if ($case === 'sum_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_sum(array_column($r['meta']['items'], 'amount')));
            }
        }
    } else if ($case === 'read_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['meta']['items'], 'amount')[1] ?? 0);
            }
        }
    } else if ($case === 'has_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['meta']['items'], 'amount')[1]);
            }
        }
    } else if ($case === 'copy_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_column($r['extra'] ?? [], 'amount');
            }
            $sum += count($out);
        }
    } else if ($case === 'count_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_column($r['extra'] ?? [], 'amount')));
            }
        }
    } else if ($case === 'sum_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_sum(array_column($r['extra'] ?? [], 'amount')));
            }
        }
    } else if ($case === 'read_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_column($r['extra'] ?? [], 'amount')[0] ?? 0);
            }
        }
    } else if ($case === 'has_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_column($r['extra'] ?? [], 'amount')[0]);
            }
        }
    } else if ($case === 'sum_amount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_sum(array_column($r['items'], 'amount')));
            }
        }
    } else if ($case === 'sum_prices') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_sum(array_column($r['items'], 'amount', 'code')));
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
        'copy_qty', 'count_qty', 'read_qty', 'has_qty', 'copy_id', 'copy_byid', 'count_byid', 'read_byid',
        'has_byid', 'copy_code', 'count_code', 'read_code', 'has_code', 'copy_records', 'count_records', 'read_records',
        'has_records', 'copy_names', 'copy_cell', 'count_cell', 'sum_cell', 'read_cell', 'has_cell', 'copy_keyed',
        'count_keyed', 'sum_keyed', 'read_keyed', 'has_keyed', 'copy_nested', 'count_nested', 'sum_nested', 'read_nested',
        'has_nested', 'copy_extra', 'count_extra', 'sum_extra', 'read_extra', 'has_extra', 'sum_amount', 'sum_prices',
    ];
    foreach ($cases as $case) {
        rowColumns($case, 128);
        $start = hrtime(true);
        $checksum = rowColumns($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
