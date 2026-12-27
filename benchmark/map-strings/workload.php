<?php
declare(strict_types=1);

function mappedStrings(string $case, int $n): int
{
    $strings = [];
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $text = match ($i % 8) {
            0 => '',
            1 => '0',
            2 => 'ALREADY',
            3 => " \t  ",
            4 => 'lower case',
            default => "  My-Name-$i \n",
        };
        $strings[] = $text;
        $row = ['name' => $text, 'meta' => ['title' => $text]];
        if ($i % 3) {
            $row['tag'] = $text;
        }
        $rows['item-' . $i] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtolower(trim($v)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtoupper(trim($v)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listTrimLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => trim(strtolower($v)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtolower(ltrim($v)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtoupper(rtrim($v)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): int => strlen(trim($v)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listCleanLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): int => strlen(strtolower(trim($v))), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtoupper(substr(trim($v), 0, 3)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => substr(strtolower($v), -4), $strings);
            $sum += count($out);
        }
    } else if ($case === 'listSlice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => trim(substr($v, 1, -1)), $strings);
            $sum += count($out);
        }
    } else if ($case === 'fieldLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower(trim($r['name'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(trim($r['name'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldTrimLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim(strtolower($r['name'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower(ltrim($r['name'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(rtrim($r['name'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(trim($r['name'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldCleanLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(strtolower(trim($r['name']))), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(substr(trim($r['name']), 0, 3)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => substr(strtolower($r['name']), -4), $rows);
            $sum += count($out);
        }
    } else if ($case === 'fieldSlice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim(substr($r['name'], 1, -1)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower(trim($r['tag'] ?? ' none ')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(trim($r['tag'] ?? ' none ')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalTrimLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim(strtolower($r['tag'] ?? ' none ')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower(ltrim($r['tag'] ?? ' none ')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(rtrim($r['tag'] ?? ' none ')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(trim($r['tag'] ?? ' none ')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalCleanLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(strtolower(trim($r['tag'] ?? ' none '))), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(substr(trim($r['tag'] ?? ' none '), 0, 3)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => substr(strtolower($r['tag'] ?? ' none '), -4), $rows);
            $sum += count($out);
        }
    } else if ($case === 'optionalSlice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim(substr($r['tag'] ?? ' none ', 1, -1)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower(trim($r['meta']['title'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(trim($r['meta']['title'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedTrimLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim(strtolower($r['meta']['title'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtolower(ltrim($r['meta']['title'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(rtrim($r['meta']['title'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(trim($r['meta']['title'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedCleanLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(strtolower(trim($r['meta']['title']))), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strtoupper(substr(trim($r['meta']['title']), 0, 3)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => substr(strtolower($r['meta']['title']), -4), $rows);
            $sum += count($out);
        }
    } else if ($case === 'nestedSlice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => trim(substr($r['meta']['title'], 1, -1)), $rows);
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
        'listLower', 'listUpper', 'listTrimLower', 'listLeft', 'listRight', 'listLength', 'listCleanLength', 'listPrefix',
        'listSuffix', 'listSlice', 'fieldLower', 'fieldUpper', 'fieldTrimLower', 'fieldLeft', 'fieldRight', 'fieldLength',
        'fieldCleanLength', 'fieldPrefix', 'fieldSuffix', 'fieldSlice', 'optionalLower', 'optionalUpper', 'optionalTrimLower', 'optionalLeft',
        'optionalRight', 'optionalLength', 'optionalCleanLength', 'optionalPrefix', 'optionalSuffix', 'optionalSlice', 'nestedLower', 'nestedUpper',
        'nestedTrimLower', 'nestedLeft', 'nestedRight', 'nestedLength', 'nestedCleanLength', 'nestedPrefix', 'nestedSuffix', 'nestedSlice',
    ];
    foreach ($cases as $case) {
        mappedStrings($case, 500);
        $start = hrtime(true);
        $checksum = mappedStrings($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
