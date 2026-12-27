<?php
declare(strict_types=1);

function mapWithParams(
    string $case, int $n, int $factor, int $offset, int $limit, string $prefix, string $suffix, string $sep,
): int {
    $numbers = [];
    $names = [];
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $numbers[] = $i - 8;
        $names[] = " User-$i ";
        $row = [
            'id' => $i + 100, 'name' => " User-$i ", 'price' => 9 + $i,
            'qty' => $i % 9, 'meta' => ['x' => $i - 24],
        ];
        if ($i % 3) {
            $row['tag'] = $i % 5 ? 'tag-' . $i : null;
        }
        $rows['row-' . $i] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'add') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $v + $offset, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'subtract') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $v - $offset, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'remaining') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $limit - $v, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'scale') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $v * $factor, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'linear') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $v * $factor + $offset, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'shift') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => ($v + $offset) * $factor, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'clamp') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => min($limit, max($offset, $v)), $numbers);
            $sum += count($out);
        }
    } else if ($case === 'floor') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => max($offset, $v - $factor), $numbers);
            $sum += count($out);
        }
    } else if ($case === 'ceiling') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => min($limit, $v * $factor), $numbers);
            $sum += count($out);
        }
    } else if ($case === 'distance') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => ($limit - $v) * $factor, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'price') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => $v['price'] + $offset, $rows);
            $sum += count($out);
        }
    } else if ($case === 'discount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => $v['price'] - $offset, $rows);
            $sum += count($out);
        }
    } else if ($case === 'quantity') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => $v['qty'] * $factor, $rows);
            $sum += count($out);
        }
    } else if ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => $v['qty'] * $v['price'] + $offset, $rows);
            $sum += count($out);
        }
    } else if ($case === 'adjusted') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => ($v['price'] - $offset) * $v['qty'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => $v['meta']['x'] + $offset, $rows);
            $sum += count($out);
        }
    } else if ($case === 'stock') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => max($v['qty'] - $offset, 0), $rows);
            $sum += count($out);
        }
    } else if ($case === 'budget') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => $limit - $v['price'] * $v['qty'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'units') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => min($limit, $v['qty'] * $factor), $rows);
            $sum += count($out);
        }
    } else if ($case === 'bytes') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): int => strlen($v['name']) + $offset, $rows);
            $sum += count($out);
        }
    } else if ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $prefix . $v, $names);
            $sum += count($out);
        }
    } else if ($case === 'suffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $v . $suffix, $names);
            $sum += count($out);
        }
    } else if ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $prefix . $v . $suffix, $names);
            $sum += count($out);
        }
    } else if ($case === 'trim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $prefix . trim($v), $names);
            $sum += count($out);
        }
    } else if ($case === 'upper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtoupper($v) . $suffix, $names);
            $sum += count($out);
        }
    } else if ($case === 'lower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $prefix . strtolower($v), $names);
            $sum += count($out);
        }
    } else if ($case === 'join') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $prefix . $sep . $v, $names);
            $sum += count($out);
        }
    } else if ($case === 'interpolate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => "{$prefix}{$v}{$suffix}", $names);
            $sum += count($out);
        }
    } else if ($case === 'version') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $v . $sep . $factor, $names);
            $sum += count($out);
        }
    } else if ($case === 'path') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => $prefix . '/' . trim($v) . $suffix, $names);
            $sum += count($out);
        }
    } else if ($case === 'label') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => $prefix . $v['name'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'key') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => $prefix . $v['id'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'file') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => $v['name'] . $suffix, $rows);
            $sum += count($out);
        }
    } else if ($case === 'route') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => $prefix . '/' . $v['meta']['x'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => $v['id'] . $sep . $v['name'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'format') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => "{$prefix}{$v['id']}{$sep}{$v['name']}", $rows);
            $sum += count($out);
        }
    } else if ($case === 'tag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => $prefix . ($v['tag'] ?? 'none'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'name') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): string => trim($v['name']) . $sep . $offset, $rows);
            $sum += count($out);
        }
    } else if ($case === 'invoice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): array => ['id' => $v['id'], 'price' => $v['price'] * $factor], $rows);
            $sum += count($out);
        }
    } else if ($case === 'record') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $v): array => ['key' => $prefix . $v['id'], 'stock' => $v['qty'] + $offset], $rows);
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
        'add', 'subtract', 'remaining', 'scale', 'linear', 'shift', 'clamp', 'floor',
        'ceiling', 'distance', 'price', 'discount', 'quantity', 'total', 'adjusted', 'nested',
        'stock', 'budget', 'units', 'bytes', 'prefix', 'suffix', 'both', 'trim',
        'upper', 'lower', 'join', 'interpolate', 'version', 'path', 'label', 'key',
        'file', 'route', 'pair', 'format', 'tag', 'name', 'invoice', 'record',
    ];
    foreach ($cases as $case) {
        mapWithParams($case, 500, 3, 7, 120, 'user', '.png', ':');
        $start = hrtime(true);
        $checksum = mapWithParams($case, $n, 3, 7, 120, 'user', '.png', ':');
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
