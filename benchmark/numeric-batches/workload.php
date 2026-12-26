<?php
declare(strict_types=1);

function sumValues(string $case, int $n): int
{
    $values = [];
    for ($i = 0; $i < 64; ++$i) {
        $values[] = ($i * 17) % 67 - 27;
    }
    $sum = 0;
    if ($case === 'sum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v;
            }
        }
    } elseif ($case === 'add') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v + 3;
            }
        }
    } elseif ($case === 'diff') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v - 2;
            }
        }
    } elseif ($case === 'mul') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v * 3;
            }
        }
    } elseif ($case === 'square') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v * $v;
            }
        }
    } elseif ($case === 'linear') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v * 3 + 1;
            }
        }
    } elseif ($case === 'neg') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += -$v;
            }
        }
    } elseif ($case === 'absolute') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += abs($v);
            }
        }
    } elseif ($case === 'minimum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += min($v, 12);
            }
        }
    } elseif ($case === 'maximum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += max(0, $v);
            }
        }
    } elseif ($case === 'clamp') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += min(20, max(0, $v));
            }
        }
    } elseif ($case === 'divide') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += intdiv($v, 3);
            }
        }
    } elseif ($case === 'modulo') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v % 7;
            }
        }
    } elseif ($case === 'mask') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v & 15;
            }
        }
    } elseif ($case === 'bits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v | 2;
            }
        }
    } elseif ($case === 'toggle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v ^ 7;
            }
        }
    } elseif ($case === 'shift') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v >> 2;
            }
        }
    } elseif ($case === 'double') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v << 1;
            }
        }
    } elseif ($case === 'cast') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += (int)$v;
            }
        }
    } elseif ($case === 'intval') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += intval($v);
            }
        }
    } elseif ($case === 'positive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v > 0 ? $v : 0;
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v ?? 0;
            }
        }
    } elseif ($case === 'odd') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += (int)(($v & 1) !== 0);
            }
        }
    } elseif ($case === 'compare') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $v) {
                $sum += $v <=> 0;
            }
        }
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'sum', 'add', 'diff', 'mul', 'square', 'linear', 'neg', 'absolute',
        'minimum', 'maximum', 'clamp', 'divide', 'modulo', 'mask', 'bits', 'toggle',
        'shift', 'double', 'cast', 'intval', 'positive', 'fallback', 'odd', 'compare',
    ];
    foreach ($cases as $case) {
        sumValues($case, 500);
        $start = hrtime(true);
        $checksum = sumValues($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
