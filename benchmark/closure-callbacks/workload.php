<?php
declare(strict_types=1);

function closureCallbacks(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $row = [
            'id' => $i + 1, 'price' => $i * 11 % 23, 'name' => ($i % 2 ? 'user' : ' item') . $i,
            'active' => $i % 3 !== 0, 'meta' => ['rank' => $i * 13 % 64],
        ];
        if ($i % 3) {
            $row['qty'] = $i % 7;
        }
        if ($i % 4) {
            $row['tag'] = 'ok';
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    $factor = 3;
    $limit = 13;
    $prefix = 'user';
    if ($case === 'mapId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r): int { return $r['id']; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return $r['meta']['rank']; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r): int { return $r['qty'] ?? 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCost') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return $r['price'] * ($r['qty'] ?? 1); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r): string { return trim($r['name']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return strlen($r['name']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r): array { return [$r['id'], $r['name']]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRow') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return ['id' => $r['id'], 'text' => trim($r['name'])]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r): string { return $r['id'] . ':' . $r['name']; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return $r['active'] ? $r['id'] : 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r): bool { return str_contains($r['name'], 'user'); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return is_string($r['tag'] ?? null); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, function (array $r): bool { return $r['active']; });
            $sum += count($out);
        }
    } else if ($case === 'filterPrice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return $r['price'] > 12; });
            $sum += count($out);
        }
    } else if ($case === 'filterTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, function (array $r): bool { return isset($r['tag']); });
            $sum += count($out);
        }
    } else if ($case === 'filterDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return $r['meta']['rank'] >= 20; });
            $sum += count($out);
        }
    } else if ($case === 'filterText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, function (array $r): bool { return str_starts_with($r['name'], 'user'); });
            $sum += count($out);
        }
    } else if ($case === 'filterList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return in_array($r['price'], [2, 7, 11], true); });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, function (array $r): bool { return $r['active'] && $r['price'] > 12; });
            $sum += count($out);
        }
    } else if ($case === 'filterEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return isset($r['qty']) || $r['meta']['rank'] === 3; });
            $sum += count($out);
        }
    } else if ($case === 'filterKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, function (array $r, int $k): bool { return $k < 30 && $r['active']; }, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'filterRange') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (int $k): bool { return $k >= 5 && $k < 32; }, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, function (array $r, int $k): bool { return $r['id'] === 62; });
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return $r['price'] > 100; });
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, function (array $r, int $k): bool { return $r['meta']['rank'] >= 0; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static function (array $r, int $k): bool { return $r['id'] !== 62; });
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, function (array $r, int $k): bool { return $r['id'] > 61; })['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static function (array $r, int $k): bool { return isset($r['missing']); })['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, function (array $r, int $k): bool { return $r['id'] === 62; }) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return $r['price'] < 0; }) ?? -1);
        }
    } else if ($case === 'reduceSum') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, function (int $sum, array $r): int { return $sum + $r['id']; }, 0);
        }
    } else if ($case === 'reduceCost') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, static function (int $sum, array $r): int { return $sum + $r['price'] * ($r['qty'] ?? 1); }, 0);
        }
    } else if ($case === 'reduceMax') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, function (int $sum, array $r): int { return max($sum, $r['price']); }, 0);
        }
    } else if ($case === 'reduceLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, static function (int $sum, array $r): int { return $sum + strlen($r['name']); }, 0);
        }
    } else if ($case === 'reduceDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, function (int $sum, array $r): int { return $sum + $r['meta']['rank']; }, 0);
        }
    } else if ($case === 'reduceFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, static function (int $sum, array $r): int { return $sum + ($r['active'] ? 1 : 0); }, 0);
        }
    } else if ($case === 'reduceSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, function (int $sum, array $r): int { return $sum + ($r['price'] > 10 ? $r['id'] : 0); }, 0);
        }
    } else if ($case === 'reduceOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_reduce($rows, static function (int $sum, array $r): int { return $sum + ($r['qty'] ?? 0); }, 0);
        }
    } else if ($case === 'mapScale') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r) use ($factor): int { return $r['price'] * $factor; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($prefix): string { return $prefix . $r['id']; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBound') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(function (array $r) use ($limit): int { return min($limit, $r['price']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterLimit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($limit): bool { return $r['price'] > $limit; });
            $sum += count($out);
        }
    } else if ($case === 'filterPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, function (array $r) use ($prefix): bool { return str_starts_with($r['name'], $prefix); });
            $sum += count($out);
        }
    } else if ($case === 'filterCombo') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($factor, $limit): bool { return $r['price'] >= $limit && $r['id'] > $factor; });
            $sum += count($out);
        }
    } else if ($case === 'sortPrice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, function (array $a, array $b): int { return $a['price'] <=> $b['price']; });
            $sum += count($out);
        }
    } else if ($case === 'sortName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static function (array $a, array $b): int { return strcmp($a['name'], $b['name']); });
            $sum += count($out);
        }
    } else if ($case === 'sortDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, function (array $a, array $b): int { return $b['meta']['rank'] <=> $a['meta']['rank']; });
            $sum += count($out);
        }
    } else if ($case === 'sortTie') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static function (array $a, array $b): int { return ($a['price'] <=> $b['price']) ?: ($a['id'] <=> $b['id']); });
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
        'mapId', 'mapDeep', 'mapOptional', 'mapCost', 'mapName', 'mapLength', 'mapPair', 'mapRow',
        'mapLabel', 'mapFlag', 'mapHas', 'mapTag', 'filterActive', 'filterPrice', 'filterTag', 'filterDeep',
        'filterText', 'filterList', 'filterBoth', 'filterEither', 'filterKey', 'filterRange', 'anyLate', 'anyMiss',
        'allFull', 'allLate', 'findLate', 'findMiss', 'keyLate', 'keyMiss', 'reduceSum', 'reduceCost',
        'reduceMax', 'reduceLength', 'reduceDeep', 'reduceFlag', 'reduceSelected', 'reduceOptional', 'mapScale', 'mapPrefix',
        'mapBound', 'filterLimit', 'filterPrefix', 'filterCombo', 'sortPrice', 'sortName', 'sortDeep', 'sortTie',
    ];
    foreach ($cases as $case) {
        closureCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = closureCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
