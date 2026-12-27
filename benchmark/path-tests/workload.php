<?php
declare(strict_types=1);

function countPaths(string $case, int $n): int
{
    $values = [];
    $rows = [];
    $samples = [
        '/index.php', '/user/', 'admin', '0', '', 'Admin', '/id-5', '  ',
        'login.php', 'ID-77', '42', 'id-12', '/assets/', 'user', 'a', '  /user/ ',
    ];
    for ($i = 0; $i < 64; ++$i) {
        $text = $samples[($i * 7) % 16];
        $values[] = $text;
        $row = ['text' => $text, 'meta' => ['text' => $text]];
        if ($i % 7) {
            $row['note'] = $i % 5 ? $text : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    if ($case === 'length') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strlen($value) > 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'short') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strlen($value) <= 4) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'exact') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strlen($value) === 5) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'bounded') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strlen($value) >= 3 && strlen($value) <= 10) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'first') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset($value[0])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'index') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset($value[3])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'last') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset($value[-1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'filled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (!empty($value[0])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'head') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (($value[0] ?? '') === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'digit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (($value[0] ?? '') !== '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'tail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (($value[-1] ?? '') === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'second') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (($value[1] ?? '') === 'd') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'guard') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== '' && $value[0] === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'end') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ($value !== '' && $value[-1] === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'issetHead') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset($value[0]) && $value[0] === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'size') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strlen($value) > 2 && $value[2] === '-') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (str_starts_with($value, '/')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'suffix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (str_ends_with($value, '.php')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'contains') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (str_contains($value, '/')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'token') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (str_contains($value, 'id')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'starts') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strpos($value, '/') === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'find') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strpos($value, 'id') !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strpos($value, '/') === false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'match') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (stripos($value, 'user') !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'slice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (substr($value, 0, 1) === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'negative') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (substr($value, -1) === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'extension') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (substr($value, -4) === '.php') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nonblank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (trim($value) !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'lower') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strtolower($value) === 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'casefold') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (strcasecmp($value, 'admin') === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'path') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['text'][0] ?? '') === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'finish') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['text'][-1] ?? '') === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'part') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row['text'][3])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'notEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!empty($row['text'][0])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'guarded') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row['text'][0]) && $row['text'][0] === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'safe') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['text'] !== '' && $row['text'][0] === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strlen($row['text']) > 2 && $row['text'][2] === '-') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['note'][0] ?? '') === '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'default') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['note'][-1] ?? '') !== '/') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['meta']['text'][0] ?? '') === '/') {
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
        'length', 'short', 'exact', 'bounded', 'first', 'index', 'last', 'filled',
        'head', 'digit', 'tail', 'second', 'guard', 'end', 'issetHead', 'size',
        'prefix', 'suffix', 'contains', 'token', 'starts', 'find', 'missing', 'match',
        'slice', 'negative', 'extension', 'nonblank', 'lower', 'casefold', 'path', 'finish',
        'part', 'notEmpty', 'guarded', 'safe', 'limit', 'optional', 'default', 'nested',
    ];
    foreach ($cases as $case) {
        countPaths($case, 500);
        $start = hrtime(true);
        $checksum = countPaths($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
