<?php
declare(strict_types=1);

function reduceCaptures(string $case, int $n): int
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
    $factor = 3;
    $fee = 2;
    $limit = 13;
    $prefix = 'user';
    $suffix = '3';
    $target = 'user23';
    if ($case === 'scale') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + $r['price'] * $factor, 0);
        }
    } else if ($case === 'fee') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($fee): int { return $sum + $r['price'] + $fee; }, 0);
        }
    } else if ($case === 'net') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ($r['price'] - $fee), 0);
        }
    } else if ($case === 'discount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($factor): int { return $sum - $r['price'] * $factor; }, 0);
        }
    } else if ($case === 'bounded') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + min($r['price'], $limit), 0);
        }
    } else if ($case === 'floorCost') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($fee): int { return $sum + max($fee, $r['price']); }, 0);
        }
    } else if ($case === 'clamp') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + min($limit, max($fee, $r['price'])), 0);
        }
    } else if ($case === 'capSum') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($limit): int { return min($limit, $sum + $r['price']); }, 0);
        }
    } else if ($case === 'maxScale') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => max($sum, $r['price'] * $factor), 0);
        }
    } else if ($case === 'maxNet') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($fee): int { return max($sum, $r['price'] - $fee); }, 0);
        }
    } else if ($case === 'qtyDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ($r['qty'] ?? $factor), 0);
        }
    } else if ($case === 'amount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($factor): int { return $sum + $r['price'] * ($r['qty'] ?? $factor); }, 0);
        }
    } else if ($case === 'qtyCost') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($r['qty'] ?? 0) * $factor, 0);
        }
    } else if ($case === 'deepScale') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($factor): int { return $sum + $r['meta']['rank'] * $factor; }, 0);
        }
    } else if ($case === 'nameBytes') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen($r['name']) + $fee, 0);
        }
    } else if ($case === 'capBytes') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($limit): int { return $sum + min($limit, strlen($r['name'])); }, 0);
        }
    } else if ($case === 'high') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($r['price'] >= $limit ? 1 : 0), 0);
        }
    } else if ($case === 'under') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($limit): int { return $sum + ($r['price'] < $limit ? $r['price'] : 0); }, 0);
        }
    } else if ($case === 'exact') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ($r['price'] === $fee ? 1 : 0), 0);
        }
    } else if ($case === 'different') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($fee): int { return $sum + ($r['price'] !== $fee ? $r['id'] : 0); }, 0);
        }
    } else if ($case === 'activeFee') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($r['active'] ? $fee : 0), 0);
        }
    } else if ($case === 'tier') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($fee, $limit, $factor): int { return $sum + ($r['price'] > $limit ? $factor : $fee); }, 0);
        }
    } else if ($case === 'over') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ($r['price'] > $limit ? $r['price'] - $limit : 0), 0);
        }
    } else if ($case === 'activeNet') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($fee): int { return $sum + ($r['active'] ? $r['price'] - $fee : 0); }, 0);
        }
    } else if ($case === 'lowCap') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($r['price'] > $limit ? $limit : $r['price']), 0);
        }
    } else if ($case === 'rank') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($limit): int { return $sum + ($r['meta']['rank'] <= $limit ? $r['price'] : 0); }, 0);
        }
    } else if ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (isset($r['qty']) ? $r['qty'] : $fee), 0);
        }
    } else if ($case === 'selected') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($limit): int { return $r['price'] >= $limit ? $sum + $r['price'] : $sum; }, 0);
        }
    } else if ($case === 'costly') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $r['price'] > $limit ? max($sum, $r['price'] * $factor) : $sum, 0);
        }
    } else if ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($limit): int { return $sum + ($r['active'] && $r['price'] > $limit ? 1 : 0); }, 0);
        }
    } else if ($case === 'range') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ($r['price'] >= $fee && $r['price'] < $limit ? $r['price'] : 0), 0);
        }
    } else if ($case === 'either') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($fee, $limit): int { return $sum + ($r['active'] || $r['price'] === $limit ? $fee : 0); }, 0);
        }
    } else if ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (str_starts_with($r['name'], $prefix) ? 1 : 0), 0);
        }
    } else if ($case === 'suffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($suffix): int { return $sum + (str_ends_with($r['name'], $suffix) ? $r['price'] : 0); }, 0);
        }
    } else if ($case === 'contains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (str_contains($r['name'], $prefix) ? strlen($r['name']) : 0), 0);
        }
    } else if ($case === 'match') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($target): int { return $sum + ($r['name'] === $target ? $r['price'] : 0); }, 0);
        }
    } else if ($case === 'notMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($r['name'] !== $target ? $fee : 0), 0);
        }
    } else if ($case === 'weighted') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($factor, $prefix): int { return $sum + (str_starts_with($r['name'], $prefix) ? $factor * $r['price'] : 0); }, 0);
        }
    } else if ($case === 'combined') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ($r['price'] > $limit && str_contains($r['name'], $prefix) ? $r['price'] : 0), 0);
        }
    } else if ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, function (int $sum, array $r) use ($fee, $limit, $factor): int { return $sum + ($r['active'] ? ($r['price'] > $limit ? $factor : $fee) : 0); }, 0);
        }
    } else {
        return -1;
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'scale', 'fee', 'net', 'discount', 'bounded', 'floorCost', 'clamp', 'capSum',
        'maxScale', 'maxNet', 'qtyDefault', 'amount', 'qtyCost', 'deepScale', 'nameBytes', 'capBytes',
        'high', 'under', 'exact', 'different', 'activeFee', 'tier', 'over', 'activeNet',
        'lowCap', 'rank', 'missing', 'selected', 'costly', 'both', 'range', 'either',
        'prefix', 'suffix', 'contains', 'match', 'notMatch', 'weighted', 'combined', 'nested',
    ];
    foreach ($cases as $case) {
        reduceCaptures($case, 128);
        $start = hrtime(true);
        $checksum = reduceCaptures($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
