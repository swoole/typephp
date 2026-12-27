<?php
declare(strict_types=1);

function mapChoices(string $case, int $n, int $offset, int $limit, string $label): int
{
    $list = [];
    $keyed = [];
    for ($i = 0; $i < 64; ++$i) {
        $row = [
            'id' => $i + 100, 'name' => " User-$i ", 'price' => 9 + $i,
            'qty' => $i % 9, 'meta' => ['n' => $i - 24, 'flag' => $i % 3 === 1],
            'code' => 'Id-' . $i, 'active' => $i % 2 === 0, 'kind' => $i % 3 ? 'a' : 'b',
        ];
        if ($i % 3) {
            $row['tag'] = $i % 5 ? 'tag-' . $i : null;
        }
        $list[] = $row;
        $keyed['row-' . $i] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'status') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['active'] ? 'enabled' : 'paused', $list);
            $sum += count($out);
        }
    } else if ($case === 'mode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['kind'] === 'a' ? 'alpha' : 'other', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'display') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['active'] ? $r['name'] : $r['code'], $list);
            $sum += count($out);
        }
    } else if ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => isset($r['tag']) ? $r['tag'] : $r['code'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'emptyTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => empty($r['tag']) ? 'none' : $r['tag'], $list);
            $sum += count($out);
        }
    } else if ($case === 'trim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['active'] ? trim($r['name']) : '', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'normalize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['kind'] === 'a' ? strtoupper($r['code']) : strtolower($r['code']), $list);
            $sum += count($out);
        }
    } else if ($case === 'path') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['qty'] > 0 ? 'item/' . $r['id'] : 'empty', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'tier') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['price'] >= $limit ? 'high' : 'low', $list);
            $sum += count($out);
        }
    } else if ($case === 'role') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['meta']['flag'] ? $r['code'] : 'guest', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'choose') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['active'] && $r['qty'] > 0 ? $r['name'] : $r['code'], $list);
            $sum += count($out);
        }
    } else if ($case === 'backup') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['active'] ? ($r['tag'] ?? 'user') : $label, $keyed);
            $sum += count($out);
        }
    } else if ($case === 'price') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['active'] ? $r['price'] : 0, $list);
            $sum += count($out);
        }
    } else if ($case === 'adjust') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['price'] > $limit ? $r['price'] - $offset : $r['price'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'total') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['qty'] > 0 ? $r['price'] * $r['qty'] : 0, $list);
            $sum += count($out);
        }
    } else if ($case === 'floor') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['qty'] < $offset ? $offset : $r['qty'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['price'] > $limit ? $limit : $r['price'], $list);
            $sum += count($out);
        }
    } else if ($case === 'free') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => !$r['active'] ? 0 : $r['qty'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'count') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['kind'] !== 'a' ? 1 : 0, $list);
            $sum += count($out);
        }
    } else if ($case === 'delta') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['active'] ? $r['id'] + $offset : $r['id'] - $offset, $keyed);
            $sum += count($out);
        }
    } else if ($case === 'len') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => isset($r['tag']) ? strlen($r['tag']) : 0, $list);
            $sum += count($out);
        }
    } else if ($case === 'points') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['meta']['flag'] ? $r['meta']['n'] : $r['qty'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['active'] ? ($r['qty'] > 0 ? 2 : 1) : 0, $list);
            $sum += count($out);
        }
    } else if ($case === 'rate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['active'] || $r['price'] < $limit ? $r['price'] : $limit, $keyed);
            $sum += count($out);
        }
    } else if ($case === 'enabled') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $r['active'] === true, $list);
            $sum += count($out);
        }
    } else if ($case === 'missing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => !isset($r['tag']), $keyed);
            $sum += count($out);
        }
    } else if ($case === 'present') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => isset($r['tag']), $list);
            $sum += count($out);
        }
    } else if ($case === 'blank') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => empty($r['tag']), $keyed);
            $sum += count($out);
        }
    } else if ($case === 'available') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $r['qty'] > 0, $list);
            $sum += count($out);
        }
    } else if ($case === 'over') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $r['price'] >= $limit, $keyed);
            $sum += count($out);
        }
    } else if ($case === 'equal') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $r['kind'] === 'a', $list);
            $sum += count($out);
        }
    } else if ($case === 'diff') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $r['kind'] !== $label, $keyed);
            $sum += count($out);
        }
    } else if ($case === 'flags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $r['active'] && $r['meta']['flag'], $list);
            $sum += count($out);
        }
    } else if ($case === 'either') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $r['active'] || $r['qty'] >= $offset, $keyed);
            $sum += count($out);
        }
    } else if ($case === 'selected') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => isset($r['tag']) && $r['tag'] !== '', $list);
            $sum += count($out);
        }
    } else if ($case === 'inverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => !$r['active'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'nullable') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): mixed => $r['active'] ? $r['name'] : null, $list);
            $sum += count($out);
        }
    } else if ($case === 'mixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): mixed => $r['qty'] === 0 ? false : $r['id'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'record') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'price' => $r['active'] ? $r['price'] : 0], $list);
            $sum += count($out);
        }
    } else if ($case === 'summary') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['name' => $r['name'], 'stock' => $r['qty'] > 0], $keyed);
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
        'status', 'mode', 'display', 'fallback', 'emptyTag', 'trim', 'normalize', 'path',
        'tier', 'role', 'choose', 'backup', 'price', 'adjust', 'total', 'floor',
        'limit', 'free', 'count', 'delta', 'len', 'points', 'nested', 'rate',
        'enabled', 'missing', 'present', 'blank', 'available', 'over', 'equal', 'diff',
        'flags', 'either', 'selected', 'inverse', 'nullable', 'mixed', 'record', 'summary',
    ];
    foreach ($cases as $case) {
        mapChoices($case, 500, 3, 42, 'b');
        $start = hrtime(true);
        $checksum = mapChoices($case, $n, 3, 42, 'b');
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
