<?php
declare(strict_types=1);

function sumChoices(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = [
            'qty' => ($i * 13) % 19, 'price' => $i % 11 + 1, 'stock' => ($i * 7) % 23 - 6,
            'active' => $i % 3 !== 0, 'flags' => ($i * 53) & 255,
            'kind' => $i % 5 < 2 ? 'sale' : 'standard', 'off' => $i % 4 ? $i % 7 : null,
            'meta' => ['qty' => $i % 10 + 1],
        ];
    }
    $sum = 0;
    if ($case === 'flag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? 1 : 0;
            }
        }
    } elseif ($case === 'select') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? $row['qty'] : 0;
            }
        }
    } elseif ($case === 'either') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? $row['qty'] : $row['stock'];
            }
        }
    } elseif ($case === 'negate') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += !$row['active'] ? 0 : $row['qty'];
            }
        }
    } elseif ($case === 'amount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? $row['qty'] * $row['price'] : 0;
            }
        }
    } elseif ($case === 'sign') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? $row['qty'] : -$row['qty'];
            }
        }
    } elseif ($case === 'positive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stock'] > 0 ? $row['stock'] : 0;
            }
        }
    } elseif ($case === 'cap') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] > 10 ? 10 : $row['qty'];
            }
        }
    } elseif ($case === 'less') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] < $row['stock'] ? $row['qty'] : $row['stock'];
            }
        }
    } elseif ($case === 'diff') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] > $row['stock'] ? $row['qty'] - $row['stock'] : 0;
            }
        }
    } elseif ($case === 'ratio') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] >= 10 ? $row['price'] * 2 : $row['price'];
            }
        }
    } elseif ($case === 'strict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] === 1 ? $row['price'] : 0;
            }
        }
    } elseif ($case === 'neq') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] !== 0 ? $row['price'] : 0;
            }
        }
    } elseif ($case === 'mask') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['flags'] & 1) ? $row['qty'] : 0;
            }
        }
    } elseif ($case === 'bits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['flags'] & 6) === 2 ? $row['qty'] * $row['price'] : 0;
            }
        }
    } elseif ($case === 'mod') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] % 2 === 0 ? $row['qty'] : 0;
            }
        }
    } elseif ($case === 'isset') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += isset($row['off']) ? $row['off'] : 0;
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += isset($row['off']) ? $row['off'] : $row['price'];
            }
        }
    } elseif ($case === 'nullable') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['off'] !== null ? $row['off'] : $row['price'];
            }
        }
    } elseif ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['off'] === null ? $row['price'] : $row['price'] - $row['off'];
            }
        }
    } elseif ($case === 'truth') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['off'] ? $row['qty'] : $row['stock'];
            }
        }
    } elseif ($case === 'shorthand') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stock'] ?: $row['price'];
            }
        }
    } elseif ($case === 'elvis') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] ?: 1;
            }
        }
    } elseif ($case === 'discount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? ($row['off'] ?? 0) : 0;
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['off'] ?? 0) > 1 ? $row['qty'] : 0;
            }
        }
    } elseif ($case === 'stock') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] && $row['stock'] > 0 ? $row['qty'] : 0;
            }
        }
    } elseif ($case === 'empty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += !empty($row['off']) ? $row['off'] : 0;
            }
        }
    } elseif ($case === 'category') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['kind'] === 'sale' ? $row['price'] : 0;
            }
        }
    } elseif ($case === 'regular') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['kind'] !== 'sale' ? $row['qty'] * $row['price'] : 0;
            }
        }
    } elseif ($case === 'deep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? $row['meta']['qty'] : 1;
            }
        }
    } elseif ($case === 'scaled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['active'] ? $row['qty'] : $row['stock']) * $row['price'];
            }
        }
    } elseif ($case === 'extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] + ($row['active'] ? $row['qty'] : 0);
            }
        }
    } elseif ($case === 'deduct') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] - ($row['off'] ?? 0);
            }
        }
    } elseif ($case === 'absolute') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row['active'] ? $row['stock'] : $row['qty']);
            }
        }
    } elseif ($case === 'bound') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max(0, $row['active'] ? $row['stock'] : $row['qty']);
            }
        }
    } elseif ($case === 'divide') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row['active'] ? $row['qty'] : $row['price'], 2);
            }
        }
    } elseif ($case === 'pages') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv(($row['active'] ? $row['qty'] : $row['price']) + 9, 10);
            }
        }
    } elseif ($case === 'round') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['active'] ? $row['qty'] : $row['stock']) & 7;
            }
        }
    } elseif ($case === 'multi') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? ($row['stock'] > 0 ? $row['stock'] : 0) : $row['qty'];
            }
        }
    } elseif ($case === 'special') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['active'] ? $row['price'] : ($row['kind'] === 'sale' ? $row['qty'] : 0);
            }
        }
    } elseif ($case === 'test') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['active'] ? $row['qty'] : $row['stock']) > 5) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'below') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['qty'] * $row['price'] < 100) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'enough') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['stock'] - $row['qty'] >= 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['qty'] + $row['price'] > $row['stock']) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'valid') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['qty'] % 3 !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'cheap') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['price'] - ($row['off'] ?? 0) < 4) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['active'] && $row['qty'] * $row['price'] > 40) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['qty'] * $row['price'] + ($row['off'] ?? 0) >= 100) {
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
        'flag', 'select', 'either', 'negate', 'amount', 'sign', 'positive', 'cap',
        'less', 'diff', 'ratio', 'strict', 'neq', 'mask', 'bits', 'mod',
        'isset', 'fallback', 'nullable', 'missing', 'truth', 'shorthand', 'elvis', 'discount',
        'optional', 'stock', 'empty', 'category', 'regular', 'deep', 'scaled', 'extra',
        'deduct', 'absolute', 'bound', 'divide', 'pages', 'round', 'multi', 'special',
        'test', 'below', 'enough', 'limit', 'valid', 'cheap', 'both', 'total',
    ];
    foreach ($cases as $case) {
        sumChoices($case, 500);
        $start = hrtime(true);
        $checksum = sumChoices($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
