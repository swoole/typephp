<?php
declare(strict_types=1);

function countFilters(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $role = ['admin', 'editor', 'user', 'guest', 'other'][$i % 5];
        $code = [200, 201, 204, 403, 404, 500, 503, 200][$i % 8];
        $rows[] = [
            'role' => $i % 4 ? $role : null,
            'alias' => $i % 3 ? $role : null,
            'from' => $role, 'to' => $i % 2 ? $role : 'user',
            'meta' => $i % 3 ? ['role' => $role] : [],
            'num' => $i % 7 ? (string)($i % 5) : null,
            'active' => [true, false, null, 1][$i % 4],
            'code' => $i % 5 ? $code : null, 'status' => $i % 3 ? $code : 404,
        ];
    }
    $wanted = 'admin';
    $roles = array_column($rows, 'role');
    $codes = array_column($rows, 'code');
    $sum = 0;
    if ($case === 'role') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') === 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'other') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? 'guest') !== 'guest') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'loose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') == 'editor') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'reverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ('admin' === ($row['role'] ?? '')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'local') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') === $wanted) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'blank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') === '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['note'] ?? '') !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['meta']['role'] ?? '') === 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'deep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['meta']['role'] ?? 'guest') !== 'guest') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'numStr') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['num'] ?? '') === '1') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'numeric') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['num'] ?? '') == '1') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'number') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['num'] ?? 0) == 1) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'bool') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['active'] ?? false) === true) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'disabled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['active'] ?? true) !== true) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'truth') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['active'] ?? false) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'flag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['active'] ?? false) && ($row['role'] ?? '') !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['code'] ?? 0) === 200) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['code'] ?? 0) >= 400) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'error') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['code'] ?? 0) >= 400 && ($row['code'] ?? 0) < 500) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'either') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') === 'admin' || ($row['role'] ?? '') === 'editor') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['from'] === $row['to']) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'changed') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['from'] !== $row['to']) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'same') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['from'] == $row['to']) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'names') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') === $row['from']) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') !== ($row['alias'] ?? '')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'fields') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['role'] ?? '') == ($row['alias'] ?? '')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'copied') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['meta']['role'] ?? '') === ($row['role'] ?? '')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'amount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['code'] ?? 0) !== $row['status']) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'compare') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['code'] ?? 0) >= ($row['status'] ?? 0)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'allow') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['role'] ?? '', ['admin', 'editor'], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'deny') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!in_array($row['role'] ?? 'guest', ['guest', 'other'], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'http') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['code'] ?? 0, [200, 201, 204], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'member') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['meta']['role'] ?? '', ['admin', 'user', 'editor'], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'strict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['num'] ?? '', ['0', '1', '2'], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nullable') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['role'] ?? null, [null, 'guest'], true)) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'short') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roles as $value) {
                if (($value ?? '') === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'defined') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roles as $value) {
                if (($value ?? '') !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'state') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codes as $value) {
                if (($value ?? 0) === 404) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'range') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codes as $value) {
                if (($value ?? 0) >= 400) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'any') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roles as $value) {
                if (in_array($value ?? '', ['admin', 'editor'], true)) {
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
        'role', 'other', 'loose', 'reverse', 'local', 'blank', 'missing', 'nested',
        'deep', 'numStr', 'numeric', 'number', 'bool', 'disabled', 'truth', 'flag',
        'code', 'limit', 'error', 'either', 'pair', 'changed', 'same', 'names',
        'both', 'fields', 'copied', 'amount', 'compare', 'allow', 'deny', 'http',
        'member', 'strict', 'nullable', 'short', 'defined', 'state', 'range', 'any',
    ];
    foreach ($cases as $case) {
        countFilters($case, 500);
        $start = hrtime(true);
        $checksum = countFilters($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
