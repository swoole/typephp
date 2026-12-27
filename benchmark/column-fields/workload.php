<?php
declare(strict_types=1);

function sumColumns(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $name = ($i % 3 ? 'log-' : 'sku-') . $i;
        $values = [$i % 7, $i % 5 + 1, $i % 4 + 2];
        $meta = [
            'label' => $name,
            'lines' => [['qty' => $i + 1, 'values' => $values, 'name' => $name]],
        ];
        if ($i % 2) {
            $meta['tag'] = null;
        }
        $rows[] = [
            $i, $i % 9 + 1, ($i * 17) % 350, ($i * 7919) & 65535,
            $i % 3 ? $i % 7 : null, ($i + 1) / 8.0, $name, $i % 4 ? ' ab' . $i . ' ' : null,
            $values, $meta,
        ];
    }
    $sum = 0;
    if ($case === 'id') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row[0];
            }
        }
    } elseif ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row[1] * $row[2] + $row[0];
            }
        }
    } elseif ($case === 'delta') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row[1] - $row[2]);
            }
        }
    } elseif ($case === 'bound') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += min(255, max(0, $row[2] - 20));
            }
        }
    } elseif ($case === 'divide') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row[2] + 99, 100);
            }
        }
    } elseif ($case === 'bits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row[3] & 15;
            }
        }
    } elseif ($case === 'shift') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row[3] >> 4) & 255;
            }
        }
    } elseif ($case === 'low') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row[3] % 32;
            }
        }
    } elseif ($case === 'discount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row[4] ?? 1) * $row[1];
            }
        }
    } elseif ($case === 'amount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)round($row[5] * $row[1], 2);
            }
        }
    } elseif ($case === 'length') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row[6]);
            }
        }
    } elseif ($case === 'trimmed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row[6]));
            }
        }
    } elseif ($case === 'part') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr($row[6], 1, 3));
            }
        }
    } elseif ($case === 'char') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ord($row[6][0]);
            }
        }
    } elseif ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with($row[6], 'sku');
            }
        }
    } elseif ($case === 'contains') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains($row[6], '42');
            }
        }
    } elseif ($case === 'end') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_ends_with($row[6], '0');
            }
        }
    } elseif ($case === 'cmp') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcasecmp($row[6], 'SKU-42') === 0);
            }
        }
    } elseif ($case === 'search') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strcspn($row[6], '-');
            }
        }
    } elseif ($case === 'split') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(explode('-', $row[6]));
            }
        }
    } elseif ($case === 'token') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(explode('-', $row[6])[1] ?? '');
            }
        }
    } elseif ($case === 'clean') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(str_replace('-', '', $row[6]));
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row[7] ?? ''));
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains($row[7] ?? '', 'ab');
            }
        }
    } elseif ($case === 'count') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count($row[8]);
            }
        }
    } elseif ($case === 'sum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_sum($row[8]);
            }
        }
    } elseif ($case === 'product') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_product($row[8]);
            }
        }
    } elseif ($case === 'highest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max($row[8]);
            }
        }
    } elseif ($case === 'keys') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_keys($row[8]));
            }
        }
    } elseif ($case === 'slice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_slice($row[8], 1, 2));
            }
        }
    } elseif ($case === 'filter') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_filter($row[8]));
            }
        }
    } elseif ($case === 'member') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)in_array(2, $row[8], true);
            }
        }
    } elseif ($case === 'key') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)array_key_exists('tag', $row[9]);
            }
        }
    } elseif ($case === 'first') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_key_first($row[8]);
            }
        }
    } elseif ($case === 'last') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_key_last($row[8]);
            }
        }
    } elseif ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row[8][0] - $row[8][1]);
            }
        }
    } elseif ($case === 'label') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row[9]['label']);
            }
        }
    } elseif ($case === 'line') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row[9]['lines'][0]['qty'] & 7;
            }
        }
    } elseif ($case === 'path') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_sum($row[9]['lines'][0]['values']);
            }
        }
    } elseif ($case === 'column') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row[9]['lines'][0]['name'] ?? '');
            }
        }
    } elseif ($case === 'active') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row[3] & 1) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'isSet') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row[7])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'flag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row[3] & 16) !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'large') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row[3] >> 4) > 127) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'valid') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row[4] ?? 0) > 2) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'index') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row[8][0] % 2 === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'equal') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row[6] === 'sku-42') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'match') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row[6][0] === 's') {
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
        'id', 'total', 'delta', 'bound', 'divide', 'bits', 'shift', 'low',
        'discount', 'amount', 'length', 'trimmed', 'part', 'char', 'prefix', 'contains',
        'end', 'cmp', 'search', 'split', 'token', 'clean', 'optional', 'fallback',
        'count', 'sum', 'product', 'highest', 'keys', 'slice', 'filter', 'member',
        'key', 'first', 'last', 'pair', 'label', 'line', 'path', 'column',
        'active', 'isSet', 'flag', 'large', 'valid', 'index', 'equal', 'match',
    ];
    foreach ($cases as $case) {
        sumColumns($case, 500);
        $start = hrtime(true);
        $checksum = sumColumns($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
