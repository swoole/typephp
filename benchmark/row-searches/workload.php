<?php
declare(strict_types=1);

function countSearches(string $case, int $n, string $token, string $prefix, string $suffix, string $name): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $path = ['/api/admin/users.json', '/api/v1/user.txt', '/docs/index.html', '/Admin/edit.php',
            '/api/user/export.csv', '/assets/admin.js', '/ADMIN', '/api/0.txt', ''][$i % 9];
        $rows[] = [
            'path' => $path, 'meta' => ['path' => $path],
            'prefix' => ['/api/', '/docs', '/admin', '', '/assets/'][$i % 5],
            'suffix' => ['.txt', '.php', '.json', '', '.csv'][$i % 5],
            'token' => ['admin', 'USER', '/', 'v1', '', '0', 'id'][$i % 7],
            'note' => $i % 4 ? $path : null,
            'query' => $i % 3 ? 'user' : null,
            'ext' => $i % 3 ? '.php' : null,
            'name' => ['Admin', 'admin', 'guest', 'user', 'editor', ''][$i % 6],
            'alias' => ['admin', 'user', 'guest', '', 'editor'][$i % 5],
        ];
    }
    $paths = array_column($rows, 'path');
    $names = array_column($rows, 'name');
    $sum = 0;
    if ($case === 'contains') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_contains($row['path'], $row['token'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_starts_with($row['path'], $row['prefix'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'suffix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_ends_with($row['path'], $row['suffix'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'exclude') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!str_contains($row['path'], $row['token'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'position') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['path'], $row['token']) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['path'], $row['token']) === false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'start') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['path'], $row['prefix']) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'notStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['path'], $row['prefix']) !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'last') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strrpos($row['path'], $row['token']) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'tail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strstr($row['path'], $row['token']) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'ignoreCase') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (stripos($row['path'], $row['token']) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'initial') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (stripos($row['path'], $row['prefix']) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'match') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strcmp($row['name'], $row['alias']) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'diff') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strcmp($row['name'], $row['alias']) !== 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'fold') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strcasecmp($row['name'], $row['alias']) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'before') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strcmp($row['name'], $row['alias']) < 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'local') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_contains($row['path'], $token)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'starts') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_starts_with($row['path'], $prefix)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'ends') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_ends_with($row['path'], $suffix)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'find') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['path'], $token) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'atZero') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['path'], $prefix) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'insensitive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (stripos($row['path'], $token) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'compare') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strcmp($row['name'], $name) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'same') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strcasecmp($row['name'], $name) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_contains($row['note'] ?? '', $token)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optionStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_starts_with($row['note'] ?? '', $row['prefix'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optionEnd') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_ends_with($row['path'], $row['ext'] ?? '.txt')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optionFind') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['note'] ?? '', $row['token']) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_contains($row['note'] ?? '', $row['query'] ?? 'admin')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_contains($row['meta']['path'], $row['token'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nestedEnd') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (str_ends_with($row['meta']['path'], $suffix)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nestedFind') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strpos($row['meta']['path'], $token) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'text') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($paths as $value) {
                if (str_contains($value, $token)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'begins') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($paths as $value) {
                if (str_starts_with($value, $prefix)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'extension') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($paths as $value) {
                if (str_ends_with($value, $suffix)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'index') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($paths as $value) {
                if (strpos($value, $token) !== false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'zero') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($paths as $value) {
                if (strpos($value, $prefix) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'absent') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($paths as $value) {
                if (stripos($value, $token) === false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'exact') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (strcmp($value, $name) === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'equals') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (strcasecmp($value, $name) === 0) {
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
        'contains', 'prefix', 'suffix', 'exclude', 'position', 'missing', 'start', 'notStart',
        'last', 'tail', 'ignoreCase', 'initial', 'match', 'diff', 'fold', 'before',
        'local', 'starts', 'ends', 'find', 'atZero', 'insensitive', 'compare', 'same',
        'optional', 'optionStart', 'optionEnd', 'optionFind', 'both', 'nested', 'nestedEnd', 'nestedFind',
        'text', 'begins', 'extension', 'index', 'zero', 'absent', 'exact', 'equals',
    ];
    foreach ($cases as $case) {
        countSearches($case, 500, 'admin', '/api/', '.txt', 'admin');
        $start = hrtime(true);
        $checksum = countSearches($case, $n, 'admin', '/api/', '.txt', 'admin');
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
