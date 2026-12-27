<?php
declare(strict_types=1);

function mapRecords(string $case, int $n): int
{
    $list = [];
    $keyed = [];
    for ($i = 0; $i < 64; ++$i) {
        $row = [
            'id' => $i + 100, 'name' => " User-$i ", 'active' => $i % 2 === 0,
            'qty' => $i % 7, 'price' => 25 + $i, 'meta' => ['x' => $i, 'y' => 63 - $i],
        ];
        if ($i % 3) {
            $row['tag'] = $i % 5 ? 'tag-' . $i : null;
        }
        $list[] = $row;
        $keyed['row-' . $i] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'listPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['name']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['name'], $r['id']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listTriple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['name'], $r['active']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listCoordinates') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['meta']['x'], $r['meta']['y']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['tag'] ?? ''], $list);
            $sum += count($out);
        }
    } else if ($case === 'listClean') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], trim($r['name'])], $list);
            $sum += count($out);
        }
    } else if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], strtolower(trim($r['name']))], $list);
            $sum += count($out);
        }
    } else if ($case === 'listTotal') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['qty'] * $r['price']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listStats') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['qty'] + 1, $r['price'] * 2], $list);
            $sum += count($out);
        }
    } else if ($case === 'listFlags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['active'], $r['tag'] ?? null, $r['qty']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'name' => $r['name']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listRename') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['value' => $r['id'], 'label' => $r['name']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listStatus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'active' => $r['active'], 'name' => $r['name']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listPoint') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['x' => $r['meta']['x'], 'y' => $r['meta']['y']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'tag' => $r['tag'] ?? 'none'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'text' => trim($r['name'])], $list);
            $sum += count($out);
        }
    } else if ($case === 'listSlug') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'slug' => strtolower(trim($r['name']))], $list);
            $sum += count($out);
        }
    } else if ($case === 'listInvoice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'total' => $r['qty'] * $r['price']], $list);
            $sum += count($out);
        }
    } else if ($case === 'listLengths') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['name' => $r['name'], 'len' => strlen($r['name'])], $list);
            $sum += count($out);
        }
    } else if ($case === 'listMeta') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'meta' => $r['meta']], $list);
            $sum += count($out);
        }
    } else if ($case === 'keyedPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['name']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['name'], $r['id']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedTriple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['name'], $r['active']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedCoordinates') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['meta']['x'], $r['meta']['y']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['tag'] ?? ''], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedClean') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], trim($r['name'])], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], strtolower(trim($r['name']))], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedTotal') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['id'], $r['qty'] * $r['price']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedStats') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['qty'] + 1, $r['price'] * 2], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedFlags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [$r['active'], $r['tag'] ?? null, $r['qty']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'name' => $r['name']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedRename') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['value' => $r['id'], 'label' => $r['name']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedStatus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'active' => $r['active'], 'name' => $r['name']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedPoint') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['x' => $r['meta']['x'], 'y' => $r['meta']['y']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'tag' => $r['tag'] ?? 'none'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'text' => trim($r['name'])], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedSlug') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'slug' => strtolower(trim($r['name']))], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedInvoice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'total' => $r['qty'] * $r['price']], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedLengths') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['name' => $r['name'], 'len' => strlen($r['name'])], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedMeta') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'meta' => $r['meta']], $keyed);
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
        'listPair', 'listReverse', 'listTriple', 'listCoordinates', 'listOptional', 'listClean', 'listLower', 'listTotal',
        'listStats', 'listFlags', 'listRecord', 'listRename', 'listStatus', 'listPoint', 'listDefault', 'listText',
        'listSlug', 'listInvoice', 'listLengths', 'listMeta', 'keyedPair', 'keyedReverse', 'keyedTriple', 'keyedCoordinates',
        'keyedOptional', 'keyedClean', 'keyedLower', 'keyedTotal', 'keyedStats', 'keyedFlags', 'keyedRecord', 'keyedRename',
        'keyedStatus', 'keyedPoint', 'keyedDefault', 'keyedText', 'keyedSlug', 'keyedInvoice', 'keyedLengths', 'keyedMeta',
    ];
    foreach ($cases as $case) {
        mapRecords($case, 500);
        $start = hrtime(true);
        $checksum = mapRecords($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
