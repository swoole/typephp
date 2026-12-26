<?php
declare(strict_types=1);

function sumPrices(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = [
            'price' => (($i * 17) % 257 + 1) / 8.0,
            'qty' => $i % 7 + 1,
            'fee' => ($i % 13 + 1) / 4.0,
            'discount' => $i % 3 ? ($i % 5) / 4.0 : null,
        ];
    }
    $sum = 0.0;
    if ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'];
            }
        }
    } elseif ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] + $row['fee'];
            }
        }
    } elseif ($case === 'delta') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] - $row['fee'];
            }
        }
    } elseif ($case === 'price') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] * $row['qty'];
            }
        }
    } elseif ($case === 'weighted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] * $row['qty'] + $row['fee'];
            }
        }
    } elseif ($case === 'net') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['price'] - $row['fee']) * $row['qty'];
            }
        }
    } elseif ($case === 'tax') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] * 1.05;
            }
        }
    } elseif ($case === 'scale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] * 100;
            }
        }
    } elseif ($case === 'rate') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] / 100.0;
            }
        }
    } elseif ($case === 'avg') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['price'] + $row['fee']) / 2;
            }
        }
    } elseif ($case === 'negative') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += -$row['price'];
            }
        }
    } elseif ($case === 'absolute') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row['price'] - $row['fee']);
            }
        }
    } elseif ($case === 'square') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] * $row['price'];
            }
        }
    } elseif ($case === 'power') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] ** 2;
            }
        }
    } elseif ($case === 'cents') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += round($row['price'], 2);
            }
        }
    } elseif ($case === 'rounded') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += round($row['price'] * $row['qty'], 2);
            }
        }
    } elseif ($case === 'floor') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += floor($row['price']);
            }
        }
    } elseif ($case === 'ceil') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ceil($row['price']);
            }
        }
    } elseif ($case === 'min') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += min(15.0, $row['price']);
            }
        }
    } elseif ($case === 'max') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max($row['price'], 5.0);
            }
        }
    } elseif ($case === 'clamp') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += min(20.0, max(5.0, $row['price']));
            }
        }
    } elseif ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] > 10.0 ? $row['price'] : 0.0;
            }
        }
    } elseif ($case === 'root') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += sqrt($row['price']);
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['discount'] ?? 0.0;
            }
        }
    } elseif ($case === 'reverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] * $row['price'];
            }
        }
    } elseif ($case === 'unit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] / $row['qty'];
            }
        }
    } elseif ($case === 'distance') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row['price'] - $row['qty']);
            }
        }
    } elseif ($case === 'balance') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max(0.0, $row['price'] - $row['fee']);
            }
        }
    } elseif ($case === 'invoice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += round($row['price'] * $row['qty'] + $row['fee'], 2);
            }
        }
    } elseif ($case === 'factor') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] * (1.0 + $row['fee']);
            }
        }
    } elseif ($case === 'discount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['price'] * $row['qty'] - ($row['discount'] ?? 0.0);
            }
        }
    } elseif ($case === 'subtotal') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['price'] + $row['fee']) / $row['qty'];
            }
        }
    }
    return (int)round($sum * 1000.0);
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'total', 'pair', 'delta', 'price', 'weighted', 'net', 'tax', 'scale',
        'rate', 'avg', 'negative', 'absolute', 'square', 'power', 'cents', 'rounded',
        'floor', 'ceil', 'min', 'max', 'clamp', 'limit', 'root', 'optional',
        'reverse', 'unit', 'distance', 'balance', 'invoice', 'factor', 'discount', 'subtotal',
    ];
    foreach ($cases as $case) {
        sumPrices($case, 500);
        $start = hrtime(true);
        $checksum = sumPrices($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
