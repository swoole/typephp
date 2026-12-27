<?php
declare(strict_types=1);

function mapLabels(string $case, int $n): int
{
    $list = [];
    $keyed = [];
    for ($i = 0; $i < 64; ++$i) {
        $row = [
            'id' => $i + 100, 'name' => " User-$i ", 'group' => 'area-' . ($i % 5),
            'first' => 'Sam' . $i, 'last' => 'Hill' . ($i % 9), 'meta' => ['x' => $i, 'y' => 63 - $i],
        ];
        if ($i % 3) {
            $row['tag'] = $i % 5 ? 'tag-' . $i : null;
        }
        $list[] = $row;
        $keyed['row-' . $i] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'listPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => 'user:' . $r['id'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['name'] . '.json', $list);
            $sum += count($out);
        }
    } else if ($case === 'listAffixes') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => '[' . $r['name'] . ']', $list);
            $sum += count($out);
        }
    } else if ($case === 'listPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['first'] . $r['last'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listFull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['first'] . ' ' . $r['last'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['group'] . '/' . $r['id'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['id'] . ': ' . $r['name'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listBounds') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['meta']['x'] . '-' . $r['meta']['y'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listAddress') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['first'] . '.' . $r['last'] . '@example.org', $list);
            $sum += count($out);
        }
    } else if ($case === 'listRoute') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => '/groups/' . $r['group'] . '/users/' . $r['id'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listDisplay') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => "{$r['last']}, {$r['first']}", $list);
            $sum += count($out);
        }
    } else if ($case === 'listKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => "user-{$r['id']}", $list);
            $sum += count($out);
        }
    } else if ($case === 'listOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => ($r['tag'] ?? 'none') . ':' . $r['id'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listFallback') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['name'] . ' ' . ($r['tag'] ?? ''), $list);
            $sum += count($out);
        }
    } else if ($case === 'listTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim($r['name']) . '!', $list);
            $sum += count($out);
        }
    } else if ($case === 'listClean') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['id'] . ':' . trim($r['name']), $list);
            $sum += count($out);
        }
    } else if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower($r['first']) . '.' . strtolower($r['last']), $list);
            $sum += count($out);
        }
    } else if ($case === 'listUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper($r['group']) . '-' . $r['id'], $list);
            $sum += count($out);
        }
    } else if ($case === 'listPretty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => ltrim($r['name']) . ' (' . $r['group'] . ')', $list);
            $sum += count($out);
        }
    } else if ($case === 'listMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['group'] . ':' . $r['id'] . ':' . ($r['tag'] ?? '-'), $list);
            $sum += count($out);
        }
    } else if ($case === 'keyedPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => 'user:' . $r['id'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['name'] . '.json', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedAffixes') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => '[' . $r['name'] . ']', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['first'] . $r['last'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedFull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['first'] . ' ' . $r['last'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['group'] . '/' . $r['id'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['id'] . ': ' . $r['name'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedBounds') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['meta']['x'] . '-' . $r['meta']['y'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedAddress') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['first'] . '.' . $r['last'] . '@example.org', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedRoute') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => '/groups/' . $r['group'] . '/users/' . $r['id'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedDisplay') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => "{$r['last']}, {$r['first']}", $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => "user-{$r['id']}", $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => ($r['tag'] ?? 'none') . ':' . $r['id'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedFallback') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['name'] . ' ' . ($r['tag'] ?? ''), $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim($r['name']) . '!', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedClean') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['id'] . ':' . trim($r['name']), $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower($r['first']) . '.' . strtolower($r['last']), $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper($r['group']) . '-' . $r['id'], $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedPretty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => ltrim($r['name']) . ' (' . $r['group'] . ')', $keyed);
            $sum += count($out);
        }
    } else if ($case === 'keyedMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['group'] . ':' . $r['id'] . ':' . ($r['tag'] ?? '-'), $keyed);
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
        'listPrefix', 'listSuffix', 'listAffixes', 'listPair', 'listFull', 'listPath', 'listLabel', 'listBounds',
        'listAddress', 'listRoute', 'listDisplay', 'listKey', 'listOptional', 'listFallback', 'listTrim', 'listClean',
        'listLower', 'listUpper', 'listPretty', 'listMixed', 'keyedPrefix', 'keyedSuffix', 'keyedAffixes', 'keyedPair',
        'keyedFull', 'keyedPath', 'keyedLabel', 'keyedBounds', 'keyedAddress', 'keyedRoute', 'keyedDisplay', 'keyedKey',
        'keyedOptional', 'keyedFallback', 'keyedTrim', 'keyedClean', 'keyedLower', 'keyedUpper', 'keyedPretty', 'keyedMixed',
    ];
    foreach ($cases as $case) {
        mapLabels($case, 500);
        $start = hrtime(true);
        $checksum = mapLabels($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
