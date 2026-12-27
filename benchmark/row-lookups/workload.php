<?php
declare(strict_types=1);

function sumLookups(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $role = ['admin', 'editor', 'user', 'guest', 'other'][$i % 5];
        $rows[] = [
            'code' => [200, 201, 204, 403, 404, 500, 503, 200][$i % 8],
            'type' => ($i * 3) % 10, 'role' => $role, 'meta' => ['role' => $role],
            'key' => ['a', 'b', 'd', 'x', 'c'][$i % 5],
            'method' => ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'GET'][$i % 7],
            'num' => (string)($i % 10), 'active' => $i % 3 !== 0,
            'qty' => ($i * 13) % 19, 'price' => $i % 11 + 1, 'off' => $i % 4 ? $i % 7 : null,
        ];
    }
    $roles = ['admin' => 3, 'editor' => 2, 'user' => 1, 'guest' => 0];
    $allowed = ['admin' => 1, 'editor' => 1, 'user' => null, 'guest' => 0];
    $codes = [200 => 1, 201 => 2, 404 => 3, 500 => 4];
    $methods = ['GET' => 1, 'POST' => 2, 'PUT' => 3, 'DELETE' => 4];
    $rates = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19];
    $roleValues = array_column($rows, 'role');
    $codeValues = array_column($rows, 'code');
    $typeValues = array_column($rows, 'type');
    $numValues = array_column($rows, 'num');
    $methodValues = array_column($rows, 'method');
    $sum = 0;
    if ($case === 'role') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $roles[$row['role']] ?? 0;
            }
        }
    } elseif ($case === 'weight') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $roles[$row['role']] ?? 1;
            }
        }
    } elseif ($case === 'code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $codes[$row['code']] ?? 0;
            }
        }
    } elseif ($case === 'packed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $rates[$row['type']] ?? 0;
            }
        }
    } elseif ($case === 'method') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $methods[$row['method']] ?? 0;
            }
        }
    } elseif ($case === 'digit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $rates[$row['num']] ?? 0;
            }
        }
    } elseif ($case === 'nullable') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $allowed[$row['role']] ?? 0;
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $roles[$row['meta']['role']] ?? 0;
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $roles[$row['role']] ?? $row['price'];
            }
        }
    } elseif ($case === 'all') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $rates[$row['type']];
            }
        }
    } elseif ($case === 'literal') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ['admin' => 3, 'editor' => 2, 'user' => 1][$row['role']] ?? 0;
            }
        }
    } elseif ($case === 'list') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += [1, 3, 5, 7, 9, 11, 13, 15, 17, 19][$row['type']];
            }
        }
    } elseif ($case === 'product') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] * ($roles[$row['role']] ?? 0);
            }
        }
    } elseif ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($codes[$row['code']] ?? 1) + $row['qty'];
            }
        }
    } elseif ($case === 'scale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $rates[$row['type']] * $row['price'];
            }
        }
    } elseif ($case === 'adjust') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($roles[$row['role']] ?? 0) - ($row['off'] ?? 0);
            }
        }
    } elseif ($case === 'cast') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)($roles[$row['role']] ?? 0);
            }
        }
    } elseif ($case === 'local') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                $sum += $roles[$value] ?? 0;
            }
        }
    } elseif ($case === 'numbers') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codeValues as $value) {
                $sum += $codes[$value] ?? 1;
            }
        }
    } elseif ($case === 'direct') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($typeValues as $value) {
                $sum += $rates[$value];
            }
        }
    } elseif ($case === 'key') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numValues as $value) {
                $sum += $rates[$value] ?? 0;
            }
        }
    } elseif ($case === 'status') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codeValues as $value) {
                $sum += $codes[$value] ?? 0;
            }
        }
    } elseif ($case === 'http') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($methodValues as $value) {
                $sum += $methods[$value] ?? 1;
            }
        }
    } elseif ($case === 'bonus') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                $sum += $allowed[$value] ?? 2;
            }
        }
    } elseif ($case === 'present') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($roles[$row['role']])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'issetNull') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($allowed[$row['role']])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'issetCode') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($codes[$row['code']])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'exists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_key_exists($row['role'], $allowed)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'existsInt') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_key_exists($row['code'], $codes)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'existsStr') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_key_exists($row['num'], $rates)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'absent') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (empty($allowed[$row['role']])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'enabled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!empty($roles[$row['role']])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'greater') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($roles[$row['role']] ?? 0) >= 2) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'equal') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($codes[$row['code']] ?? 0) === 3) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'truth') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($allowed[$row['role']] ?? false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($roles[$row['role']]) && $row['qty'] > 5) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'contains') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                if (isset($roles[$value])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'has') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                if (array_key_exists($value, $allowed)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'filled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                if (!empty($allowed[$value])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'valid') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                if (($roles[$value] ?? 0) > 1) {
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
        'role', 'weight', 'code', 'packed', 'method', 'digit', 'nullable', 'nested',
        'fallback', 'all', 'literal', 'list', 'product', 'total', 'scale', 'adjust',
        'cast', 'local', 'numbers', 'direct', 'key', 'status', 'http', 'bonus',
        'present', 'issetNull', 'issetCode', 'exists', 'existsInt', 'existsStr', 'absent', 'enabled',
        'greater', 'equal', 'truth', 'both', 'contains', 'has', 'filled', 'valid',
    ];
    foreach ($cases as $case) {
        sumLookups($case, 500);
        $start = hrtime(true);
        $checksum = sumLookups($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
