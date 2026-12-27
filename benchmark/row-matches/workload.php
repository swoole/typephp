<?php
declare(strict_types=1);

function sumMatches(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $role = ['admin', 'editor', 'user', 'guest', 'other'][$i % 5];
        $rows[] = [
            'code' => [200, 201, 204, 403, 404, 500, 503, 200][$i % 8],
            'type' => ($i * 3) % 10, 'role' => $role, 'meta' => ['role' => $role],
            'key' => ['a', 'b', 'd', 'x', 'c'][$i % 5],
            'method' => ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'GET'][$i % 7],
            'id' => [0, '0', false, '1', null, '2', '3'][$i % 7], 'active' => $i % 3 !== 0,
            'qty' => ($i * 13) % 19, 'price' => $i % 11 + 1, 'off' => $i % 4 ? $i % 7 : null,
        ];
    }
    $codeValues = array_column($rows, 'code');
    $typeValues = array_column($rows, 'type');
    $roleValues = array_column($rows, 'role');
    $methodValues = array_column($rows, 'method');
    $keyValues = array_column($rows, 'key');
    $idValues = array_column($rows, 'id');
    $activeValues = array_column($rows, 'active');
    $sum = 0;
    if ($case === 'code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['code']) { 200 => 1, default => 0 };
            }
        }
    } elseif ($case === 'status') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['code']) { 200 => 1, 404 => 2, 500 => 3, default => 0 };
            }
        }
    } elseif ($case === 'group') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['code']) { 200, 201, 204 => 1, 400, 404 => 2, default => 3 };
            }
        }
    } elseif ($case === 'dense') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['type']) { 0 => 10, 1 => 12, 2 => 16, 3 => 22, 4 => 28, 5 => 30, 6 => 42, default => 1 };
            }
        }
    } elseif ($case === 'sparse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['code']) { 100 => 1, 200 => 2, 201 => 3, 204 => 4, 400 => 5, 401 => 6, 403 => 7, 404 => 8, 500 => 9, default => 0 };
            }
        }
    } elseif ($case === 'choice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['type']) { 0 => $row['qty'], 1 => $row['price'], default => 0 };
            }
        }
    } elseif ($case === 'defaulted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['code']) { 500 => 0, 404 => 1, default => $row['qty'] };
            }
        }
    } elseif ($case === 'weighted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['type']) { 0, 1 => $row['qty'] * $row['price'], 2 => $row['qty'], default => 0 };
            }
        }
    } elseif ($case === 'role') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['role']) { 'admin' => 2, default => 1 };
            }
        }
    } elseif ($case === 'roles') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['role']) { 'admin' => 3, 'editor' => 2, 'user' => 1, default => 0 };
            }
        }
    } elseif ($case === 'staff') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['role']) { 'admin', 'editor' => 5, 'guest', 'user' => 1, default => 0 };
            }
        }
    } elseif ($case === 'method') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['method']) { 'GET' => 1, 'POST' => 2, 'PUT' => 3, 'DELETE' => 4, 'PATCH' => 5, default => 0 };
            }
        }
    } elseif ($case === 'letters') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['key']) { 'a' => 3, 'b' => 7, 'c' => 8, 'x' => 1, default => 0 };
            }
        }
    } elseif ($case === 'numeric') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['id']) { '0' => 1, '1' => 2, '2' => 3, default => 4 };
            }
        }
    } elseif ($case === 'strict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['id']) { 0 => 1, '0' => 2, false => 3, null => 4, default => 0 };
            }
        }
    } elseif ($case === 'active') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['active']) { true => 7, false => 2, default => 0 };
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['off']) { null => 0, 0 => 1, 1, 2 => 2, default => 3 };
            }
        }
    } elseif ($case === 'coalesce') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['off'] ?? 0) { 0 => 0, 1 => 2, default => 4 };
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['meta']['role']) { 'admin' => 1, 'user' => 2, default => 0 };
            }
        }
    } elseif ($case === 'quantity') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['role']) { 'admin' => $row['qty'], 'editor' => $row['price'], default => 1 };
            }
        }
    } elseif ($case === 'rate') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['qty'] * match ($row['role']) { 'admin' => 5, 'editor' => 3, default => 1 };
            }
        }
    } elseif ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match ($row['code']) { 404, 500 => 0, default => 2 } + $row['price'];
            }
        }
    } elseif ($case === 'divisor') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv(match ($row['code']) { 200 => 10, 201 => 5, default => 0 }, 2);
            }
        }
    } elseif ($case === 'range') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += match (true) { $row['qty'] > 15 => 3, $row['qty'] > 5 => 2, default => 1 };
            }
        }
    } elseif ($case === 'codes') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codeValues as $value) {
                $sum += match ($value) { 200 => 1, 404 => 2, 500 => 3, default => 0 };
            }
        }
    } elseif ($case === 'accepted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codeValues as $value) {
                $sum += match ($value) { 200, 201, 204 => 1, default => 0 };
            }
        }
    } elseif ($case === 'types') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($typeValues as $value) {
                $sum += match ($value) { 0 => 1, 1 => 3, 2 => 6, 3 => 9, 4 => 12, 5 => 18, default => 0 };
            }
        }
    } elseif ($case === 'words') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                $sum += match ($value) { 'admin' => 5, 'editor' => 2, 'user' => 1, default => 0 };
            }
        }
    } elseif ($case === 'verbs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($methodValues as $value) {
                $sum += match ($value) { 'GET', 'HEAD' => 1, 'POST', 'PUT' => 2, 'DELETE' => 3, default => 0 };
            }
        }
    } elseif ($case === 'strings') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($keyValues as $value) {
                $sum += match ($value) { 'a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, default => 0 };
            }
        }
    } elseif ($case === 'mixed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($idValues as $value) {
                $sum += match ($value) { false => 1, null => 2, 0 => 3, '0' => 4, default => 0 };
            }
        }
    } elseif ($case === 'enabled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($activeValues as $value) {
                $sum += match ($value) { true => 1, false => 2, default => 3 };
            }
        }
    } elseif ($case === 'success') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['code']) { 200, 201, 204 => true, default => false }) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'error') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['code']) { 400, 403, 404, 500 => true, default => false }) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'read') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['method']) { 'GET', 'HEAD' => true, default => false }) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'modify') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['method']) { 'POST', 'PUT', 'PATCH', 'DELETE' => true, default => false }) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'allowed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['role']) { 'admin', 'editor' => true, default => false }) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'ignore') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['type']) { 0, 1, 2 => false, default => true }) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'level') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['role']) { 'admin' => 3, 'editor' => 2, default => 1 } >= 2) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'access') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (match ($row['type']) { 0 => $row['active'], default => false }) {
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
        'code', 'status', 'group', 'dense', 'sparse', 'choice', 'defaulted', 'weighted',
        'role', 'roles', 'staff', 'method', 'letters', 'numeric', 'strict', 'active',
        'optional', 'coalesce', 'nested', 'quantity', 'rate', 'total', 'divisor', 'range',
        'codes', 'accepted', 'types', 'words', 'verbs', 'strings', 'mixed', 'enabled',
        'success', 'error', 'read', 'modify', 'allowed', 'ignore', 'level', 'access',
    ];
    foreach ($cases as $case) {
        sumMatches($case, 500);
        $start = hrtime(true);
        $checksum = sumMatches($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
