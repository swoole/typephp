<?php
declare(strict_types=1);

function mapRows(string $case, int $n): int
{
    $rows = [];
    $byCode = [];
    $names = [' North ', "East\t", 'West', 'South', 'CITY', 'town'];
    for ($i = 0; $i < 64; ++$i) {
        $name = $names[$i % 6];
        $row = [
            'id' => $i, 'name' => $name, 'info' => ['city' => $names[($i * 5 + 2) % 6]],
            'label' => $i % 4 ? $name : null, 'qty' => $i % 5 + 1, 'price' => 2 * $i + 3,
        ];
        $rows[] = $row;
        $byCode['item-' . $i] = $row;
    }
    $sum = 0;
    $out = [];
    $line = '';
    if ($case === 'listId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['id'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'listName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['name'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'listNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['info']['city'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'listDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['label'] ?? 'unknown', $rows);
            $sum += count($out);
        }
    } else if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower($r['name']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'listUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper($r['info']['city']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'listTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim($r['name']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'listLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen($r['name']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'listPlus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['id'] + 1, $rows);
            $sum += count($out);
        }
    } else if ($case === 'listProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['qty'] * $r['price'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'keyedId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['id'], $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['name'], $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['info']['city'], $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $r['label'] ?? 'unknown', $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower($r['name']), $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper($r['info']['city']), $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim($r['name']), $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen($r['name']), $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedPlus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['id'] + 1, $byCode);
            $sum += count($out);
        }
    } else if ($case === 'keyedProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['qty'] * $r['price'], $byCode);
            $sum += count($out);
        }
    } else if ($case === 'valuesId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): int => $r['id'], $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): string => $r['name'], $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): string => $r['info']['city'], $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): string => $r['label'] ?? 'unknown', $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): string => strtolower($r['name']), $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): string => strtoupper($r['info']['city']), $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): string => trim($r['name']), $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): int => strlen($r['name']), $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesPlus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): int => $r['id'] + 1, $byCode));
            $sum += count($out);
        }
    } else if ($case === 'valuesProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_values(array_map(static fn(array $r): int => $r['qty'] * $r['price'], $byCode));
            $sum += count($out);
        }
    } else if ($case === 'joinId') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): int => $r['id'], $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinName') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): string => $r['name'], $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinNested') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): string => $r['info']['city'], $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): string => $r['label'] ?? 'unknown', $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinLower') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): string => strtolower($r['name']), $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): string => strtoupper($r['info']['city']), $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): string => trim($r['name']), $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinLength') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): int => strlen($r['name']), $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinPlus') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): int => $r['id'] + 1, $rows));
            $sum += strlen($line);
        }
    } else if ($case === 'joinProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $line = implode(',', array_map(static fn(array $r): int => $r['qty'] * $r['price'], $rows));
            $sum += strlen($line);
        }
    } else {
        return -1;
    }
    return $sum + crc32(serialize($out) . $line);
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'listId', 'listName', 'listNested', 'listDefault', 'listLower', 'listUpper', 'listTrim', 'listLength',
        'listPlus', 'listProduct', 'keyedId', 'keyedName', 'keyedNested', 'keyedDefault', 'keyedLower', 'keyedUpper',
        'keyedTrim', 'keyedLength', 'keyedPlus', 'keyedProduct', 'valuesId', 'valuesName', 'valuesNested', 'valuesDefault',
        'valuesLower', 'valuesUpper', 'valuesTrim', 'valuesLength', 'valuesPlus', 'valuesProduct', 'joinId', 'joinName',
        'joinNested', 'joinDefault', 'joinLower', 'joinUpper', 'joinTrim', 'joinLength', 'joinPlus', 'joinProduct',
    ];
    foreach ($cases as $case) {
        mapRows($case, 500);
        $start = hrtime(true);
        $checksum = mapRows($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
