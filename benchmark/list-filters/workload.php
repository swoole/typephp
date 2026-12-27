<?php
declare(strict_types=1);

function countMatches(string $case, int $n): int
{
    $values = [];
    $samples = [0, 200, 201, 404, -3, 0.0, 1.5, '', '0', '42', '1.5', 'admin', 'editor', 'guest', true, false,
        null, [], [3, 5], ['id' => 2]];
    for ($i = 0; $i < 64; ++$i) {
        $values[] = $samples[($i * 7) % 20];
    }
    $sum = 0;
    if ($case === 'present') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'absent') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (!isset($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nil') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === null) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'defined') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== null) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'yes') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === true) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'no') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'valid') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'active') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'empty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (empty($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'filled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (!empty($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'not') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (!$value) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'zero') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nonzero') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'blank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'visible') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'textZero') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'name') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'reverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ('admin' !== $value) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'status') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === 200) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'accepted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === 200 || $value === 201) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== null && $value !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'notBlank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== null && $value !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === null || $value === '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'exists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset($value) && $value !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'strict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== false && $value !== 0 && $value !== '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'roles') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === 'editor' || $value === 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'either') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value === false || $value === null || $value === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'ints') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_int($value) && $value !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'text') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_string($value) && $value !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'flag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_bool($value) && $value) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'list') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_array($value) && !empty($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'simple') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_scalar($value) && !is_bool($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'numbers') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_numeric($value) && $value !== '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'keys') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((is_string($value) || is_int($value)) && !empty($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'inStatus') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (in_array($value, [200, 201, 204], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'inName') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (in_array($value, ['editor', 'admin'], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'inBool') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (in_array($value, [true, false], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'exclude') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (!in_array($value, [null, false, ''], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'zeros') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (in_array($value, [0, '0', false], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'inKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset($value) && in_array($value, ['0', 0, 'admin'], true)) {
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
        'present', 'absent', 'nil', 'defined', 'yes', 'no', 'valid', 'active',
        'empty', 'filled', 'not', 'zero', 'nonzero', 'blank', 'visible', 'textZero',
        'name', 'reverse', 'status', 'accepted', 'both', 'notBlank', 'missing', 'exists',
        'strict', 'roles', 'either', 'ints', 'text', 'flag', 'list', 'simple',
        'numbers', 'keys', 'inStatus', 'inName', 'inBool', 'exclude', 'zeros', 'inKey',
    ];
    foreach ($cases as $case) {
        countMatches($case, 500);
        $start = hrtime(true);
        $checksum = countMatches($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
