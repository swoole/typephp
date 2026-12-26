<?php
declare(strict_types=1);

function sumLists(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $list = [$i % 11, $i % 5 - 2, $i % 7 + 1];
        if ($i % 3 === 0) {
            $list[] = 4;
        }
        $meta = ['qty' => $i % 8, 'price' => $i + 1];
        if ($i % 2) {
            $meta['stock'] = $i;
        }
        $rows[] = [
            'id' => $i % 7, 'items' => $list, 'meta' => $meta,
            'tags' => $i % 3 ? ['new', 'sale'] : ['new'], 'extra' => $i % 4 ? $list : null,
        ];
    }
    $sum = 0;
    if ($case === 'count') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count($row['items']);
            }
        }
    } elseif ($case === 'sum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_sum($row['items']);
            }
        }
    } elseif ($case === 'product') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_product($row['items']);
            }
        }
    } elseif ($case === 'max') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max($row['items']);
            }
        }
    } elseif ($case === 'min') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += min($row['items']);
            }
        }
    } elseif ($case === 'filter') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_filter($row['items']));
            }
        }
    } elseif ($case === 'values') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_values($row['meta']));
            }
        }
    } elseif ($case === 'keys') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_keys($row['meta']));
            }
        }
    } elseif ($case === 'slice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_slice($row['items'], 1, 2));
            }
        }
    } elseif ($case === 'member') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)in_array(3, $row['items'], true);
            }
        }
    } elseif ($case === 'search') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(array_search(3, $row['items'], true) !== false);
            }
        }
    } elseif ($case === 'lookup') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)array_key_exists('stock', $row['meta']);
            }
        }
    } elseif ($case === 'packed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)array_is_list($row['items']);
            }
        }
    } elseif ($case === 'first') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(array_key_first($row['meta']) === 'qty');
            }
        }
    } elseif ($case === 'last') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(array_key_last($row['meta']) === 'stock');
            }
        }
    } elseif ($case === 'firstkey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(array_key_first($row['items']) === 0);
            }
        }
    } elseif ($case === 'lastkey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)array_key_last($row['items']);
            }
        }
    } elseif ($case === 'tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)in_array('sale', $row['tags'], true);
            }
        }
    } elseif ($case === 'match') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)in_array($row['id'], $row['items'], true);
            }
        }
    } elseif ($case === 'defaulted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count($row['extra'] ?? []);
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_sum($row['extra'] ?? []);
            }
        }
    } elseif ($case === 'mapped') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_sum(array_map('abs', $row['items']));
            }
        }
    } elseif ($case === 'union') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count($row['meta'] + ['stock' => 0]);
            }
        }
    } elseif ($case === 'merge') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_merge($row['meta'], ['qty' => 0]));
            }
        }
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'count', 'sum', 'product', 'max', 'min', 'filter', 'values', 'keys',
        'slice', 'member', 'search', 'lookup', 'packed', 'first', 'last', 'firstkey',
        'lastkey', 'tags', 'match', 'defaulted', 'optional', 'mapped', 'union', 'merge',
    ];
    foreach ($cases as $case) {
        sumLists($case, 500);
        $start = hrtime(true);
        $checksum = sumLists($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
