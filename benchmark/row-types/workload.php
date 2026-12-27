<?php
declare(strict_types=1);

function countTypes(string $case, int $n): int
{
    $rows = [];
    $samples = [0, 12, -3, 0.0, 1.5, '', '0', '42', '1.5', 'admin', true, false, null, [], [3, 5], ['id' => 2]];
    for ($i = 0; $i < 64; ++$i) {
        $sample = $samples[($i * 7) % 16];
        $rows[] = [
            'value' => $sample,
            'meta' => ['value' => $sample],
            'extra' => $i % 3 ? ['value' => $sample] : [],
        ];
    }
    $values = array_column($rows, 'value');
    $sum = 0;
    if ($case === 'int') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_int($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'string') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_string($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'bool') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_bool($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'float') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_float($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'scalar') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_scalar($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'numeric') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_numeric($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'array') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_array($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'null') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_null($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'countable') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_countable($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'iterable') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_iterable($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_string($row['meta']['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'deep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_array($row['meta']['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'decimal') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_numeric($row['meta']['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nestedInt') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_int($row['meta']['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nestedNull') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_null($row['meta']['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nestedScalar') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_scalar($row['meta']['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_string($row['extra']['value'] ?? null)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'items') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_array($row['extra']['value'] ?? null)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'amount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_numeric($row['extra']['value'] ?? '')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_null($row['extra']['value'] ?? null)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_int($row['value'] ?? 0)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'label') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_string($row['value'] ?? '')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'enabled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_bool($row['value'] ?? false)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'set') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row['value']) && is_string($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'positive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_int($row['value']) && $row['value'] > 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nonempty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_string($row['value']) && $row['value'] !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'list') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_array($row['value']) && count($row['value']) > 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'number') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_int($row['value']) || is_float($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'key') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (is_string($row['value']) || is_int($row['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'present') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!is_null($row['meta']['value'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vInt') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_int($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vStr') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_string($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vBool') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_bool($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vNum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_numeric($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vSimple') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_scalar($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vArray') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_array($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vNull') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_null($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vList') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_iterable($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vCount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_countable($value)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (is_string($value) || is_int($value)) {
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
        'int', 'string', 'bool', 'float', 'scalar', 'numeric', 'array', 'null',
        'countable', 'iterable', 'nested', 'deep', 'decimal', 'nestedInt', 'nestedNull', 'nestedScalar',
        'optional', 'items', 'amount', 'missing', 'fallback', 'label', 'enabled', 'set',
        'positive', 'nonempty', 'list', 'number', 'key', 'present', 'vInt', 'vStr',
        'vBool', 'vNum', 'vSimple', 'vArray', 'vNull', 'vList', 'vCount', 'vKey',
    ];
    foreach ($cases as $case) {
        countTypes($case, 500);
        $start = hrtime(true);
        $checksum = countTypes($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
