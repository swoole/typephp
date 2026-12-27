<?php
declare(strict_types=1);

function reduceRows(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = [
            'price' => 2 * $i + 9, 'discount' => $i % 6, 'qty' => $i % 5 + 1,
            'name' => 'item-' . $i, 'info' => ['fee' => $i % 9],
            'active' => $i % 3 !== 0, 'bonus' => $i % 4 ? $i % 7 : null,
            'status' => ['open', 'paid', 'paid', 'void', 'open'][$i % 5],
        ];
    }
    $sum = 0;
    if ($case === 'typedSum') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + $r['price'], 0);
        }
    } else if ($case === 'typedNested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + $r['info']['fee'], 0);
        }
    } else if ($case === 'typedDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['bonus'] ?? 0), 0);
        }
    } else if ($case === 'typedUnits') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + $r['qty'] * $r['price'], 0);
        }
    } else if ($case === 'typedNet') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + $r['price'] - $r['discount'], 0);
        }
    } else if ($case === 'typedDifference') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['price'] - $r['discount']), 0);
        }
    } else if ($case === 'typedBalance') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s - $r['price'], 10000);
        }
    } else if ($case === 'typedLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + strlen($r['name']), 0);
        }
    } else if ($case === 'typedMin') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => min($s, $r['price']), 1000);
        }
    } else if ($case === 'typedMax') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => max($s, $r['price']), 0);
        }
    } else if ($case === 'typedActive') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['active'] ? 1 : 0), 0);
        }
    } else if ($case === 'typedStatus') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['status'] === 'paid' ? 1 : 0), 0);
        }
    } else if ($case === 'typedOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + (isset($r['bonus']) ? 1 : 0), 0);
        }
    } else if ($case === 'typedThreshold') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['qty'] >= 3 ? 1 : 0), 0);
        }
    } else if ($case === 'typedSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['active'] ? $r['price'] : 0), 0);
        }
    } else if ($case === 'typedPaid') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $r['status'] === 'paid' ? $s + $r['price'] : $s, 0);
        }
    } else if ($case === 'typedCost') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $r['active'] ? $s + $r['qty'] * $r['price'] : $s, 0);
        }
    } else if ($case === 'typedEither') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['active'] || $r['qty'] > 3 ? 1 : 0), 0);
        }
    } else if ($case === 'typedBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['active'] && $r['status'] === 'paid' ? $r['qty'] : 0), 0);
        }
    } else if ($case === 'typedChoice') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $s, array $r): int => $s + ($r['active'] ? $r['price'] : $r['discount']), 0);
        }
    } else if ($case === 'plainSum') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + $r['price'], 0);
        }
    } else if ($case === 'plainNested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + $r['info']['fee'], 0);
        }
    } else if ($case === 'plainDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['bonus'] ?? 0), 0);
        }
    } else if ($case === 'plainUnits') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + $r['qty'] * $r['price'], 0);
        }
    } else if ($case === 'plainNet') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + $r['price'] - $r['discount'], 0);
        }
    } else if ($case === 'plainDifference') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['price'] - $r['discount']), 0);
        }
    } else if ($case === 'plainBalance') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s - $r['price'], 10000);
        }
    } else if ($case === 'plainLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + strlen($r['name']), 0);
        }
    } else if ($case === 'plainMin') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => min($s, $r['price']), 1000);
        }
    } else if ($case === 'plainMax') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => max($s, $r['price']), 0);
        }
    } else if ($case === 'plainActive') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['active'] ? 1 : 0), 0);
        }
    } else if ($case === 'plainStatus') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['status'] === 'paid' ? 1 : 0), 0);
        }
    } else if ($case === 'plainOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + (isset($r['bonus']) ? 1 : 0), 0);
        }
    } else if ($case === 'plainThreshold') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['qty'] >= 3 ? 1 : 0), 0);
        }
    } else if ($case === 'plainSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['active'] ? $r['price'] : 0), 0);
        }
    } else if ($case === 'plainPaid') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $r['status'] === 'paid' ? $s + $r['price'] : $s, 0);
        }
    } else if ($case === 'plainCost') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $r['active'] ? $s + $r['qty'] * $r['price'] : $s, 0);
        }
    } else if ($case === 'plainEither') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['active'] || $r['qty'] > 3 ? 1 : 0), 0);
        }
    } else if ($case === 'plainBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['active'] && $r['status'] === 'paid' ? $r['qty'] : 0), 0);
        }
    } else if ($case === 'plainChoice') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn($s, $r) => $s + ($r['active'] ? $r['price'] : $r['discount']), 0);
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
        'typedSum', 'typedNested', 'typedDefault', 'typedUnits', 'typedNet', 'typedDifference', 'typedBalance', 'typedLength',
        'typedMin', 'typedMax', 'typedActive', 'typedStatus', 'typedOptional', 'typedThreshold', 'typedSelected', 'typedPaid',
        'typedCost', 'typedEither', 'typedBoth', 'typedChoice', 'plainSum', 'plainNested', 'plainDefault', 'plainUnits',
        'plainNet', 'plainDifference', 'plainBalance', 'plainLength', 'plainMin', 'plainMax', 'plainActive', 'plainStatus',
        'plainOptional', 'plainThreshold', 'plainSelected', 'plainPaid', 'plainCost', 'plainEither', 'plainBoth', 'plainChoice',
    ];
    foreach ($cases as $case) {
        reduceRows($case, 500);
        $start = hrtime(true);
        $checksum = reduceRows($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
