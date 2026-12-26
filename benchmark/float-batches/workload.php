<?php
declare(strict_types=1);

function sumAmounts(string $case, int $n): int
{
    $values = [];
    for ($i = 0; $i < 64; ++$i) {
        $values[] = (($i * 17) % 257 + 1) / 8.0;
    }
    $sum = 0.0;
    if ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v;
            }
        }
    } elseif ($case === 'increase') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v + 0.5;
            }
        }
    } elseif ($case === 'discount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v - 1.25;
            }
        }
    } elseif ($case === 'tax') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v * 1.05;
            }
        }
    } elseif ($case === 'scale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v * 100;
            }
        }
    } elseif ($case === 'ratio') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v / 100.0;
            }
        }
    } elseif ($case === 'half') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v / 2;
            }
        }
    } elseif ($case === 'square') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v * $v;
            }
        }
    } elseif ($case === 'weighted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v * 1.5 + 0.25;
            }
        }
    } elseif ($case === 'power') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v ** 2;
            }
        }
    } elseif ($case === 'pow') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += pow($v, 2);
            }
        }
    } elseif ($case === 'neg') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += -$v;
            }
        }
    } elseif ($case === 'root') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += sqrt($v);
            }
        }
    } elseif ($case === 'absolute') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += abs($v);
            }
        }
    } elseif ($case === 'floor') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += floor($v);
            }
        }
    } elseif ($case === 'ceil') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += ceil($v);
            }
        }
    } elseif ($case === 'round') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += round($v);
            }
        }
    } elseif ($case === 'cents') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += round($v, 2);
            }
        }
    } elseif ($case === 'minimum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += min($v, 15.0);
            }
        }
    } elseif ($case === 'maximum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += max(5.0, $v);
            }
        }
    } elseif ($case === 'clamp') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += min(20.0, max(5.0, $v));
            }
        }
    } elseif ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v > 10.0 ? $v : 0.0;
            }
        }
    } elseif ($case === 'finite') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += (int)is_finite($v);
            }
        }
    } elseif ($case === 'log') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += log($v);
            }
        }
    }
    return (int)round($sum * 1000.0);
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'total', 'increase', 'discount', 'tax', 'scale', 'ratio', 'half', 'square',
        'weighted', 'power', 'pow', 'neg', 'root', 'absolute', 'floor', 'ceil',
        'round', 'cents', 'minimum', 'maximum', 'clamp', 'limit', 'finite', 'log',
    ];
    foreach ($cases as $case) {
        sumAmounts($case, 500);
        $start = hrtime(true);
        $checksum = sumAmounts($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
