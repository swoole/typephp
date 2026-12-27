<?php
declare(strict_types=1);

function mapNames(string $case, int $n): int
{
    $rows = [];
    $labels = ["  North City  ", "South", "WESTERN", "  east", "Central PARK", "local  ", "Remote\t", "Other"];
    for ($i = 0; $i < 64; ++$i) {
        $name = $labels[($i * 5 + intdiv($i, 7)) % 8];
        $rows[] = [
            'id' => $i, 'code' => 'item_' . $i, 'name' => $name,
            'meta' => ['name' => $name], 'alias' => $i % 5 ? $name : null,
        ];
    }
    $sum = 0;
    $out = [];
    if ($case === 'listTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = trim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtolower($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtoupper($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listNormalize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtolower(trim($row['name']));
            }
            $sum += count($out);
        }
    } else if ($case === 'listPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = substr($row['name'], 0, 5);
            }
            $sum += count($out);
        }
    } else if ($case === 'listTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = substr($row['name'], -3);
            }
            $sum += count($out);
        }
    } else if ($case === 'listLtrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ltrim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = rtrim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = trim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = strtolower($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = strtoupper($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexNormalize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = strtolower(trim($row['name']));
            }
            $sum += count($out);
        }
    } else if ($case === 'indexPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = substr($row['name'], 0, 5);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = substr($row['name'], -3);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLtrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ltrim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = rtrim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = trim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = strtolower($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = strtoupper($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeNormalize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = strtolower(trim($row['name']));
            }
            $sum += count($out);
        }
    } else if ($case === 'codePrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = substr($row['name'], 0, 5);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = substr($row['name'], -3);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLtrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = ltrim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = rtrim($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = trim($row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtolower($row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtoupper($row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedNormalize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtolower(trim($row['meta']['name']));
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = substr($row['meta']['name'], 0, 5);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = substr($row['meta']['name'], -3);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLtrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ltrim($row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = rtrim($row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = trim($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtolower($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtoupper($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalNormalize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = strtolower(trim($row['alias'] ?? ''));
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = substr($row['alias'] ?? '', 0, 5);
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = substr($row['alias'] ?? '', -3);
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLtrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ltrim($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalRight') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = rtrim($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else {
        return -1;
    }
    return $sum + crc32(json_encode($out));
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'listTrim', 'listLower', 'listUpper', 'listNormalize', 'listPrefix', 'listTail', 'listLtrim', 'listRight',
        'indexTrim', 'indexLower', 'indexUpper', 'indexNormalize', 'indexPrefix', 'indexTail', 'indexLtrim', 'indexRight',
        'codeTrim', 'codeLower', 'codeUpper', 'codeNormalize', 'codePrefix', 'codeTail', 'codeLtrim', 'codeRight',
        'nestedTrim', 'nestedLower', 'nestedUpper', 'nestedNormalize', 'nestedPrefix', 'nestedTail', 'nestedLtrim', 'nestedRight',
        'optionalTrim', 'optionalLower', 'optionalUpper', 'optionalNormalize', 'optionalPrefix', 'optionalTail', 'optionalLtrim', 'optionalRight',
    ];
    foreach ($cases as $case) {
        mapNames($case, 500);
        $start = hrtime(true);
        $checksum = mapNames($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
