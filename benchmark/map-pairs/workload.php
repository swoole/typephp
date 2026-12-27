<?php
declare(strict_types=1);

function mapPairs(string $case, int $n): int
{
    $ids = [];
    $counts = [];
    $names = [];
    $labels = [];
    $products = [];
    $orders = [];
    for ($i = 0; $i < 64; ++$i) {
        $name = $i % 2 ? 'Alice' : ' Bob ';
        $label = $i % 3 ? 'example.com' : 'test.org';
        $ids[] = $i;
        $counts[] = $i % 5 + 1;
        $names[] = $name;
        $labels[] = $label;
        $item = ['id' => $i, 'price' => $i * 2, 'name' => $name, 'meta' => ['n' => $i + 1]];
        if ($i % 2) {
            $item['fee'] = 3;
        }
        $products['sku' . $i] = $item;
        $orders[500 - $i] = ['qty' => $i % 4, 'kind' => $label];
    }
    $sum = 0;
    $out = [];
    if ($case === 'add') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => $a + $b, $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'minus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => $a - $b, $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'product') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => $a * $b, $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'minimum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => min($a, $b), $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'maximum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => max($a, $b), $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'weighted') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => $a * 3 + $b, $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'offset') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => $a + $b + 7, $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'bounded') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => max(0, $a - $b), $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'scale') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => ($a + $b) * 2, $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'reverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $a, int $b): int => $b - $a, $ids, $counts);
            $sum += count($out);
        }
    } else if ($case === 'join') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => $a . $b, $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'path') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => $a . '/' . $b, $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => '/' . $a . '/' . $b, $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'email') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => strtolower($a) . '@' . $b, $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'tag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => trim($a) . ':' . trim($b), $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'upper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => strtoupper($a) . '-' . $b, $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'label') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => "$b ($a)", $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'length') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): int => strlen($a) + strlen($b), $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'longer') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): int => max(strlen($a), strlen($b)), $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'choose') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $a, string $b): string => str_starts_with($a, 'A') ? $a : $b, $names, $labels);
            $sum += count($out);
        }
    } else if ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): array => [$a, $b], $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'swap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): array => [$b, $a], $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'record') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): array => ['id' => $a, 'name' => $b], $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'badge') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): string => $b . '#' . $a, $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'heading') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): string => $a . '. ' . trim($b), $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'fields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): array => ['key' => $a, 'text' => strtoupper($b)], $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'sizes') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): array => [$a, strlen($b)], $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): string => $a > 10 ? $b : 'low', $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'named') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): array => [$a, $b, $a . ':' . $b], $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'updated') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn($a, $b): array => ['next' => $a + 1, 'text' => trim($b)], $ids, $names);
            $sum += count($out);
        }
    } else if ($case === 'rowAdd') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): int => $a['id'] + $b['qty'], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowCost') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): int => $a['price'] * $b['qty'], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): int => ($a['fee'] ?? 0) + $b['qty'], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): string => $a['name'] . ':' . $b['kind'], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): int => $a['meta']['n'] + $b['qty'], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): array => [$a['id'], $b['kind']], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowObject') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): array => ['name' => $a['name'], 'qty' => $b['qty']], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowTotal') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): array => ['id' => $a['id'], 'total' => $a['price'] * $b['qty']], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowChoose') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): string => $b['qty'] > 1 ? $a['name'] : $b['kind'], $products, $orders);
            $sum += count($out);
        }
    } else if ($case === 'rowName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $a, array $b): string => $b['kind'] . '/' . strtolower($a['name']), $products, $orders);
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
        'add', 'minus', 'product', 'minimum', 'maximum', 'weighted', 'offset', 'bounded',
        'scale', 'reverse', 'join', 'path', 'prefix', 'email', 'tag', 'upper',
        'label', 'length', 'longer', 'choose', 'pair', 'swap', 'record', 'badge',
        'heading', 'fields', 'sizes', 'fallback', 'named', 'updated', 'rowAdd', 'rowCost',
        'rowOptional', 'rowLabel', 'rowNested', 'rowList', 'rowObject', 'rowTotal', 'rowChoose', 'rowName',
    ];
    foreach ($cases as $case) {
        mapPairs($case, 500);
        $start = hrtime(true);
        $checksum = mapPairs($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
