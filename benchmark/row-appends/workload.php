<?php
declare(strict_types=1);

function appendNames(string $case, int $n): int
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
    $out = '';
    if ($case === 'fieldValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'fieldCsv') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['name'] . ',';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'fieldTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= 'item:' . $row['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'fieldWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '<b>' . $row['name'] . '</b>';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'fieldPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['code'] . ':' . $row['name'] . ';';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'fieldId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['id'] . '-' . $row['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'fieldPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '/' . $row['code'] . '/' . $row['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'fieldLine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['name'] . ':' . $row['id'] . "\n";
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['meta']['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedCsv') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['meta']['name'] . ',';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= 'item:' . $row['meta']['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '<b>' . $row['meta']['name'] . '</b>';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['code'] . ':' . $row['meta']['name'] . ';';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['id'] . '-' . $row['meta']['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '/' . $row['code'] . '/' . $row['meta']['name'];
            }
            $sum += strlen($out);
        }
    } else if ($case === 'nestedLine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['meta']['name'] . ':' . $row['id'] . "\n";
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= ($row['alias'] ?? '');
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalCsv') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= ($row['alias'] ?? '') . ',';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= 'item:' . ($row['alias'] ?? '');
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '<b>' . ($row['alias'] ?? '') . '</b>';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['code'] . ':' . ($row['alias'] ?? '') . ';';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['id'] . '-' . ($row['alias'] ?? '');
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '/' . $row['code'] . '/' . ($row['alias'] ?? '');
            }
            $sum += strlen($out);
        }
    } else if ($case === 'optionalLine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= ($row['alias'] ?? '') . ':' . $row['id'] . "\n";
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= trim($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanCsv') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= trim($row['name']) . ',';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= 'item:' . trim($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '<b>' . trim($row['name']) . '</b>';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['code'] . ':' . trim($row['name']) . ';';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['id'] . '-' . trim($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '/' . $row['code'] . '/' . trim($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'cleanLine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= trim($row['name']) . ':' . $row['id'] . "\n";
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= strtolower($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerCsv') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= strtolower($row['name']) . ',';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= 'item:' . strtolower($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '<b>' . strtolower($row['name']) . '</b>';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['code'] . ':' . strtolower($row['name']) . ';';
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= $row['id'] . '-' . strtolower($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= '/' . $row['code'] . '/' . strtolower($row['name']);
            }
            $sum += strlen($out);
        }
    } else if ($case === 'lowerLine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = '';
            foreach ($rows as $row) {
                $out .= strtolower($row['name']) . ':' . $row['id'] . "\n";
            }
            $sum += strlen($out);
        }
    } else {
        return -1;
    }
    return $sum + crc32($out);
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'fieldValue', 'fieldCsv', 'fieldTag', 'fieldWrap', 'fieldPair', 'fieldId', 'fieldPath', 'fieldLine',
        'nestedValue', 'nestedCsv', 'nestedTag', 'nestedWrap', 'nestedPair', 'nestedId', 'nestedPath', 'nestedLine',
        'optionalValue', 'optionalCsv', 'optionalTag', 'optionalWrap', 'optionalPair', 'optionalId', 'optionalPath', 'optionalLine',
        'cleanValue', 'cleanCsv', 'cleanTag', 'cleanWrap', 'cleanPair', 'cleanId', 'cleanPath', 'cleanLine',
        'lowerValue', 'lowerCsv', 'lowerTag', 'lowerWrap', 'lowerPair', 'lowerId', 'lowerPath', 'lowerLine',
    ];
    foreach ($cases as $case) {
        appendNames($case, 500);
        $start = hrtime(true);
        $checksum = appendNames($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
