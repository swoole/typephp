<?php
declare(strict_types=1);

function countMatches(string $case, int $n): int
{
    $rows = [];
    $allowed = ['red' => true, 'blue' => true];
    $colors = ['red', 'blue', 'green', 'gray'];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = [
            'qty' => $i % 13, 'price' => $i % 7 + 1, 'active' => $i % 3 !== 0,
            'discount' => $i % 3 ? null : $i % 5, 'kind' => $colors[$i % 4],
            'status' => $i % 7, 'name' => 'item' . $i, 'meta' => $i % 4 ? ['id' => $i] : [],
        ];
    }
    $count = 0;
    if ($case === 'flag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['active']) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'present') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row['discount'])) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'filled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!empty($row['discount'])) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'exists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_key_exists('discount', $row)) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'isnull') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['discount'] === null) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'typed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_int($row['discount'])) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'same') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['kind'] === 'red') {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'diff') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['kind'] !== 'blue') {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'loose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['kind'] == 'red') {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'status') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['status'] === 1) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['qty'] > 4) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['qty'] >= $row['price']) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['active'] && $row['qty'] > 4) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'either') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['kind'] === 'red' || $row['kind'] === 'blue') {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'range') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['qty'] >= 2 && $row['qty'] < 8) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row['discount']) && $row['discount'] > 1) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'defaulted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['discount'] ?? 0) > 1) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'member') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['kind'], ['red', 'blue'], true)) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'codes') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['status'], [1, 3, 5], true)) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'lookup') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($allowed[$row['kind']])) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_starts_with($row['name'], 'item1')) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'length') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strlen($row['name']) > 5) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row['meta']['id'])) {
                    ++$count;
                }
            }
        }
    } elseif ($case === 'child') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['meta']['id'] ?? 0) > 32) {
                    ++$count;
                }
            }
        }
    }
    return $count;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'flag', 'present', 'filled', 'exists', 'isnull', 'typed', 'same', 'diff',
        'loose', 'status', 'limit', 'pair', 'both', 'either', 'range', 'optional',
        'defaulted', 'member', 'codes', 'lookup', 'prefix', 'length', 'nested', 'child',
    ];
    foreach ($cases as $case) {
        countMatches($case, 500);
        $start = hrtime(true);
        $checksum = countMatches($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
