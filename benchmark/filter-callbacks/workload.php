<?php
declare(strict_types=1);

function filterRows(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = [
            'id' => $i, 'active' => $i % 3 !== 1, 'rank' => $i % 7,
            'role' => ['admin', 'user', 'guest', 'staff', 'guest'][$i % 5],
            'meta' => ['open' => $i % 5 > 1], 'alias' => ['ok', null, '', '0', 'user'][$i % 5],
        ];
    }
    $sum = 0;
    $out = [];
    if ($case === 'countActive') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['active']));
        }
    } else if ($case === 'countFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['active'] === true));
        }
    } else if ($case === 'countRole') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['role'] === 'admin'));
        }
    } else if ($case === 'countOther') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['role'] !== 'guest'));
        }
    } else if ($case === 'countRank') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['rank'] >= 3));
        }
    } else if ($case === 'countExists') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => isset($r['alias'])));
        }
    } else if ($case === 'countFilled') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => !empty($r['alias'])));
        }
    } else if ($case === 'countPath') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['meta']['open']));
        }
    } else if ($case === 'countBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['active'] && $r['rank'] > 1));
        }
    } else if ($case === 'countEither') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += count(array_filter($rows, static fn(array $r): bool => $r['active'] || $r['role'] === 'admin'));
        }
    } else if ($case === 'keepActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active']);
            $sum += count($out);
        }
    } else if ($case === 'keepFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active'] === true);
            $sum += count($out);
        }
    } else if ($case === 'keepRole') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['role'] === 'admin');
            $sum += count($out);
        }
    } else if ($case === 'keepOther') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['role'] !== 'guest');
            $sum += count($out);
        }
    } else if ($case === 'keepRank') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['rank'] >= 3);
            $sum += count($out);
        }
    } else if ($case === 'keepExists') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset($r['alias']));
            $sum += count($out);
        }
    } else if ($case === 'keepFilled') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => !empty($r['alias']));
            $sum += count($out);
        }
    } else if ($case === 'keepPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['meta']['open']);
            $sum += count($out);
        }
    } else if ($case === 'keepBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active'] && $r['rank'] > 1);
            $sum += count($out);
        }
    } else if ($case === 'keepEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active'] || $r['role'] === 'admin');
            $sum += count($out);
        }
    } else if ($case === 'valuesActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['active']));
            $sum += count($out);
        }
    } else if ($case === 'valuesFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['active'] === true));
            $sum += count($out);
        }
    } else if ($case === 'valuesRole') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['role'] === 'admin'));
            $sum += count($out);
        }
    } else if ($case === 'valuesOther') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['role'] !== 'guest'));
            $sum += count($out);
        }
    } else if ($case === 'valuesRank') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['rank'] >= 3));
            $sum += count($out);
        }
    } else if ($case === 'valuesExists') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => isset($r['alias'])));
            $sum += count($out);
        }
    } else if ($case === 'valuesFilled') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => !empty($r['alias'])));
            $sum += count($out);
        }
    } else if ($case === 'valuesPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['meta']['open']));
            $sum += count($out);
        }
    } else if ($case === 'valuesBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['active'] && $r['rank'] > 1));
            $sum += count($out);
        }
    } else if ($case === 'valuesEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_filter($rows, static fn(array $r): bool => $r['active'] || $r['role'] === 'admin'));
            $sum += count($out);
        }
    } else if ($case === 'keysActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['active']));
            $sum += count($out);
        }
    } else if ($case === 'keysFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['active'] === true));
            $sum += count($out);
        }
    } else if ($case === 'keysRole') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['role'] === 'admin'));
            $sum += count($out);
        }
    } else if ($case === 'keysOther') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['role'] !== 'guest'));
            $sum += count($out);
        }
    } else if ($case === 'keysRank') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['rank'] >= 3));
            $sum += count($out);
        }
    } else if ($case === 'keysExists') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => isset($r['alias'])));
            $sum += count($out);
        }
    } else if ($case === 'keysFilled') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => !empty($r['alias'])));
            $sum += count($out);
        }
    } else if ($case === 'keysPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['meta']['open']));
            $sum += count($out);
        }
    } else if ($case === 'keysBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['active'] && $r['rank'] > 1));
            $sum += count($out);
        }
    } else if ($case === 'keysEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_keys(array_filter($rows, static fn(array $r): bool => $r['active'] || $r['role'] === 'admin'));
            $sum += count($out);
        }
    } else {
        return -1;
    }
    return $sum + crc32(serialize($out));
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'countActive', 'countFlag', 'countRole', 'countOther', 'countRank', 'countExists', 'countFilled', 'countPath',
        'countBoth', 'countEither', 'keepActive', 'keepFlag', 'keepRole', 'keepOther', 'keepRank', 'keepExists',
        'keepFilled', 'keepPath', 'keepBoth', 'keepEither', 'valuesActive', 'valuesFlag', 'valuesRole', 'valuesOther',
        'valuesRank', 'valuesExists', 'valuesFilled', 'valuesPath', 'valuesBoth', 'valuesEither', 'keysActive', 'keysFlag',
        'keysRole', 'keysOther', 'keysRank', 'keysExists', 'keysFilled', 'keysPath', 'keysBoth', 'keysEither',
    ];
    foreach ($cases as $case) {
        filterRows($case, 500);
        $start = hrtime(true);
        $checksum = filterRows($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
