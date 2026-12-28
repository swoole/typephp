<?php
declare(strict_types=1);

function chainCallbacks(string $case, int $n): int
{
    $rows = [];
    $limit = 5;
    $names = ['  User.TXT ', '  ', 'Ada', 'User.xml', 'uSER.txt ', '', ' 0 ', 'admin'];
    $states = ['OK', ' ok ', 'New', 'Busy'];
    for ($i = 0; $i < 64; ++$i) {
        $name = $names[$i % 8];
        $row = [
            'id' => $i + 1, 'name' => $name, 'code' => ($i % 2 ? 'ID' : 'NOPE') . ($i % 4 ? $i : '00'),
            'active' => $i % 2 === 0, 'state' => $i === 63 ? ' end ' : $states[$i % 4],
            'meta' => ['label' => $name],
        ];
        if ($i % 3) {
            $row['note'] = $i % 7 ? $name : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterBlank') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => trim($r['name']) === '');
            $sum += count($out);
        }
    } else if ($case === 'filterName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return trim($r['name']) !== ''; });
            $sum += count($out);
        }
    } else if ($case === 'filterState') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strtolower($r['state']) === 'ok');
            $sum += count($out);
        }
    } else if ($case === 'filterUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strtoupper(trim($r['state'])) !== 'NEW');
            $sum += count($out);
        }
    } else if ($case === 'filterPart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => substr($r['code'], 0, 2) === 'ID');
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return trim($r['note'] ?? '') !== ''; });
            $sum += count($out);
        }
    } else if ($case === 'filterLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(trim($r['name'])) > $limit);
            $sum += count($out);
        }
    } else if ($case === 'filterNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(rtrim($r['meta']['label'])) >= 4);
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && strtolower(trim($r['state'])) === 'ok');
            $sum += count($out);
        }
    } else if ($case === 'filterPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return str_starts_with(ltrim($r['name']), 'User'); });
            $sum += count($out);
        }
    } else if ($case === 'filterSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => str_ends_with(rtrim($r['name']), '.TXT'));
            $sum += count($out);
        }
    } else if ($case === 'filterContains') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_contains(trim($r['note'] ?? ''), 'x'));
            $sum += count($out);
        }
    } else if ($case === 'filterFold') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => str_contains(strtolower($r['name']), 'user'));
            $sum += count($out);
        }
    } else if ($case === 'filterChain') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return str_starts_with(strtolower(trim($r['name'])), 'user'); });
            $sum += count($out);
        }
    } else if ($case === 'mapEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => trim($r['name']) === '', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCase') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => strtolower(trim($r['state'])) === 'ok', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => trim($r['note'] ?? '') !== '', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return substr($r['code'], -2) === '00'; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => str_starts_with(strtoupper(trim($r['name'])), 'USER'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_ends_with(strtolower(rtrim($r['name'])), '.txt'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapContains') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => str_contains(strtolower(trim($r['note'] ?? '')), 'x'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChosen') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return trim($r['name']) !== '' ? $r['id'] : 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => strlen(trim($r['name'])) >= 4, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(trim($r['note'] ?? '')) + 1, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [trim($r['name']) === '', strtolower($r['state']) === 'ok'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return ['id' => $r['id'], 'valid' => trim($r['note'] ?? '') !== '']; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => trim($r['state']) === 'end' && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => str_contains(strtolower($r['name']), 'bad') || $k > 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => strlen(trim($r['state'])) > 0 && $k < 64);
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static function (array $r, int $k): bool { return strtoupper(trim($r['state'])) !== 'END' && $k < 64; });
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => str_ends_with(trim($r['state']), 'end') && $k > 0)['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => strlen(trim($r['note'] ?? '')) > 30 || $k > 100)['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, fn(array $r, int $k): bool => str_starts_with(strtolower(trim($r['state'])), 'end') && $k > 0) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return substr($r['code'], 0, 2) === 'XX' || $k > 100; }) ?? -1);
        }
    } else if ($case === 'reduceLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(trim($r['name'])), 0);
        }
    } else if ($case === 'reduceOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + strlen(trim($r['note'] ?? '')), 0);
        }
    } else if ($case === 'reduceEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (trim($r['name']) === '' ? 1 : 0), 0);
        }
    } else if ($case === 'reduceCase') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (strtolower(trim($r['state'])) === 'ok' ? $r['id'] : 0); }, 0);
        }
    } else if ($case === 'reduceContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (str_contains(strtolower($r['name']), 'user') ? 1 : 0), 0);
        }
    } else if ($case === 'reduceShort') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (strlen(trim($r['name'])) < $limit ? 1 : 0), 0);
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
        'filterBlank', 'filterName', 'filterState', 'filterUpper', 'filterPart', 'filterDefault', 'filterLength', 'filterNested',
        'filterBoth', 'filterPrefix', 'filterSuffix', 'filterContains', 'filterFold', 'filterChain', 'mapEmpty', 'mapCase',
        'mapFlag', 'mapCode', 'mapPrefix', 'mapSuffix', 'mapContains', 'mapChosen', 'mapLength', 'mapDefault',
        'mapPair', 'mapRecord', 'anyLate', 'anyMiss', 'allFull', 'allLate', 'findLate', 'findMiss',
        'keyLate', 'keyMiss', 'reduceLength', 'reduceOptional', 'reduceEmpty', 'reduceCase', 'reduceContains', 'reduceShort',
    ];
    foreach ($cases as $case) {
        chainCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = chainCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
