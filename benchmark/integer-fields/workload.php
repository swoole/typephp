<?php
declare(strict_types=1);

function sumIntegers(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = [
            'id' => $i + 1, 'qty' => ($i * 17) % 47 + 1, 'cost' => $i % 13 + 2,
            'delta' => $i - 31, 'flags' => ($i * 7919) & 65535, 'mask' => $i % 16,
            'extra' => $i % 3 ? $i : null,
        ];
    }
    $sum = 0;
    if ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'];
            }
        }
    } elseif ($case === 'add') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] + 3;
            }
        }
    } elseif ($case === 'minus') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] - 1;
            }
        }
    } elseif ($case === 'scale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] * 3;
            }
        }
    } elseif ($case === 'price') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] * $row['cost'];
            }
        }
    } elseif ($case === 'linear') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] * 3 + 1;
            }
        }
    } elseif ($case === 'net') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['qty'] - 1) * $row['cost'];
            }
        }
    } elseif ($case === 'neg') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += -$row['delta'];
            }
        }
    } elseif ($case === 'absolute') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row['delta']);
            }
        }
    } elseif ($case === 'distance') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row['qty'] - 12);
            }
        }
    } elseif ($case === 'minimum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += min($row['qty'], 10);
            }
        }
    } elseif ($case === 'stock') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max(0, $row['qty'] - 5);
            }
        }
    } elseif ($case === 'divide') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row['qty'], 3);
            }
        }
    } elseif ($case === 'pages') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row['qty'] + 9, 10);
            }
        }
    } elseif ($case === 'average') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row['qty'] + $row['cost'], 2);
            }
        }
    } elseif ($case === 'mod') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['id'] % 7;
            }
        }
    } elseif ($case === 'mask') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['flags'] & 15;
            }
        }
    } elseif ($case === 'toggle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['flags'] ^ 3;
            }
        }
    } elseif ($case === 'set') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['flags'] | 4;
            }
        }
    } elseif ($case === 'shift') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['flags'] >> 2;
            }
        }
    } elseif ($case === 'twice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] << 1;
            }
        }
    } elseif ($case === 'byte') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['flags'] >> 8) & 255;
            }
        }
    } elseif ($case === 'bit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(($row['flags'] & 4) !== 0);
            }
        }
    } elseif ($case === 'all') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(($row['flags'] & 3) === 3);
            }
        }
    } elseif ($case === 'odd') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(($row['id'] % 2) === 1);
            }
        }
    } elseif ($case === 'enabled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['flags'] & 1) ? 1 : 0;
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['extra'] ?? 0) & 7;
            }
        }
    } elseif ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['flags'] & $row['mask'];
            }
        }
    } elseif ($case === 'packed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['qty'] << 8) | $row['cost'];
            }
        }
    } elseif ($case === 'bucket') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['id'] - 1) % 10;
            }
        }
    } elseif ($case === 'roundup') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['qty'] + 7) & ~7;
            }
        }
    } elseif ($case === 'positive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['delta'] > 0 ? $row['delta'] : 0;
            }
        }
    } elseif ($case === 'tier') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row['qty'] * $row['cost'], 10);
            }
        }
    } elseif ($case === 'discount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max(0, $row['cost'] * $row['qty'] - 100);
            }
        }
    } elseif ($case === 'adjust') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row['delta'] + 3);
            }
        }
    } elseif ($case === 'remain') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['extra'] ?? 0) + $row['qty'] * 2;
            }
        }
    } elseif ($case === 'offset') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['id'] - 1) * 16;
            }
        }
    } elseif ($case === 'modpair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['qty'] + $row['cost']) % 10;
            }
        }
    } elseif ($case === 'inverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['flags'] & ~3;
            }
        }
    } elseif ($case === 'combine') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['flags'] & 255) | ($row['mask'] << 8);
            }
        }
    } elseif ($case === 'active') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['flags'] & 1) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'none') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['flags'] & 12) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'any') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['flags'] & 5) !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'high') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['flags'] >> 8) > 127) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'cycle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['id'] % 5 === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((($row['extra'] ?? 0) & 2) !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'allowed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['flags'] & $row['mask']) !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'group') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (intdiv($row['id'] - 1, 8) === 2) {
                    ++$sum;
                }
            }
        }
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'total', 'add', 'minus', 'scale', 'price', 'linear', 'net', 'neg',
        'absolute', 'distance', 'minimum', 'stock', 'divide', 'pages', 'average', 'mod',
        'mask', 'toggle', 'set', 'shift', 'twice', 'byte', 'bit', 'all',
        'odd', 'enabled', 'optional', 'pair', 'packed', 'bucket', 'roundup', 'positive',
        'tier', 'discount', 'adjust', 'remain', 'offset', 'modpair', 'inverse', 'combine',
        'active', 'none', 'any', 'high', 'cycle', 'fallback', 'allowed', 'group',
    ];
    foreach ($cases as $case) {
        sumIntegers($case, 500);
        $start = hrtime(true);
        $checksum = sumIntegers($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
