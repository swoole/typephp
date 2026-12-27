<?php
declare(strict_types=1);

function typeCallbacks(string $case, int $n): int
{
    $values = [];
    $rows = [];
    $sample = [0, 13, -7, '42', ' a ', '', true, false, null, 0.0, 4.5, [], [2], ['a' => 1], '0', '2e3'];
    for ($i = 0; $i < 64; ++$i) {
        $v = $sample[$i % 16];
        $values[] = $v;
        $row = [
            'id' => $i + 1, 'v' => $v, 'info' => ['x' => $sample[15 - ($i % 16)]],
            'late' => $i === 61 ? 'done' : $i,
        ];
        if ($i % 3) {
            $row['tag'] = $v;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterInt') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_int($r['v']));
            $sum += count($out);
        }
    } else if ($case === 'filterText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_string($r['v']));
            $sum += count($out);
        }
    } else if ($case === 'filterList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_array($r['v']));
            $sum += count($out);
        }
    } else if ($case === 'filterNull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_null($r['v']));
            $sum += count($out);
        }
    } else if ($case === 'filterScalar') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_scalar($r['v']));
            $sum += count($out);
        }
    } else if ($case === 'filterNumeric') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_numeric($r['v']));
            $sum += count($out);
        }
    } else if ($case === 'filterOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_string($r['tag'] ?? null));
            $sum += count($out);
        }
    } else if ($case === 'filterDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_bool($r['info']['x']));
            $sum += count($out);
        }
    } else if ($case === 'filterNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_int($r['v']) || is_float($r['v']));
            $sum += count($out);
        }
    } else if ($case === 'filterPositive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => is_int($r['v']) && $r['v'] > 0);
            $sum += count($out);
        }
    } else if ($case === 'mapInt') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => is_int($r['v']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFloat') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => is_float($r['v']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBool') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => is_bool($r['v']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapScalar') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => is_scalar($r['v']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNumeric') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => is_numeric($r['v']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => is_array($r['info']['x']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => is_numeric($r['tag'] ?? ''), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => is_string($r['v']) ? trim($r['v']) : '', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapAmount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => is_int($r['v']) ? $r['v'] * 2 : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFlags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'set' => !is_null($r['v'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => is_string($r['late']));
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => is_array($r['late']));
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => is_scalar($r['late']));
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => is_int($r['late']));
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => !is_int($r['late']))['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => is_null($r['late']))['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => is_string($r['late'])) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => is_float($r['late'])) ?? -1);
        }
    } else if ($case === 'filterValueInt') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(mixed $v): bool => is_int($v));
            $sum += count($out);
        }
    } else if ($case === 'filterValueText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(mixed $v): bool => is_string($v));
            $sum += count($out);
        }
    } else if ($case === 'filterValueNumeric') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(mixed $v): bool => is_numeric($v));
            $sum += count($out);
        }
    } else if ($case === 'filterValueScalar') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(mixed $v): bool => is_scalar($v));
            $sum += count($out);
        }
    } else if ($case === 'filterValueNull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(mixed $v): bool => !is_null($v));
            $sum += count($out);
        }
    } else if ($case === 'filterValueNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(mixed $v): bool => is_int($v) || is_float($v));
            $sum += count($out);
        }
    } else if ($case === 'mapValueString') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(mixed $v): bool => is_string($v), $values);
            $sum += count($out);
        }
    } else if ($case === 'mapValueNumeric') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(mixed $v): bool => is_numeric($v), $values);
            $sum += count($out);
        }
    } else if ($case === 'mapValueArray') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(mixed $v): bool => is_array($v), $values);
            $sum += count($out);
        }
    } else if ($case === 'mapValueLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(mixed $v): int => is_string($v) ? strlen($v) : 0, $values);
            $sum += count($out);
        }
    } else if ($case === 'anyValueMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($values, static fn(mixed $v, int $key): bool => is_object($v));
        }
    } else if ($case === 'allValuePass') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($values, static fn(mixed $v, int $key): bool => !is_object($v));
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
        'filterInt', 'filterText', 'filterList', 'filterNull', 'filterScalar', 'filterNumeric', 'filterOptional', 'filterDeep',
        'filterNumber', 'filterPositive', 'mapInt', 'mapFloat', 'mapBool', 'mapScalar', 'mapNumeric', 'mapDeep',
        'mapOptional', 'mapValue', 'mapAmount', 'mapFlags', 'anyLate', 'anyMiss', 'allFull', 'allLate',
        'findLate', 'findMiss', 'keyLate', 'keyMiss', 'filterValueInt', 'filterValueText', 'filterValueNumeric', 'filterValueScalar',
        'filterValueNull', 'filterValueNumber', 'mapValueString', 'mapValueNumeric', 'mapValueArray', 'mapValueLength', 'anyValueMiss', 'allValuePass',
    ];
    foreach ($cases as $case) {
        typeCallbacks($case, 500);
        $start = hrtime(true);
        $checksum = typeCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
