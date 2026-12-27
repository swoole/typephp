<?php
declare(strict_types=1);

function selectColumns(string $case, int $n): int
{
    $rows = [];
    $labels = ["  North City  ", "South", "WESTERN", "  east", "Central PARK", "local  ", "Remote\t", "Other"];
    for ($i = 0; $i < 64; ++$i) {
        $name = $labels[($i * 5 + intdiv($i, 7)) % 8];
        $rows[] = [$i, 'item_' . $i, $name, [$name], $i % 5 ? $name : null];
    }
    $sum = 0;
    $out = [];
    if ($case === 'listPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'listRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'name' => $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'listTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], $row[1], $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'listFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'listDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[2], $row[4] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'listLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['label' => $row[2], 'value' => $row[0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'listTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], trim($row[2])];
            }
            $sum += count($out);
        }
    } else if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'name' => strtolower($row[2])];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = [$row[0], $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = ['id' => $row[0], 'name' => $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = [$row[0], $row[1], $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = [$row[2], $row[4] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = ['label' => $row[2], 'value' => $row[0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = [$row[0], trim($row[2])];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[0]] = ['id' => $row[0], 'name' => strtolower($row[2])];
            }
            $sum += count($out);
        }
    } else if ($case === 'codePair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = [$row[0], $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = ['id' => $row[0], 'name' => $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = [$row[0], $row[1], $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[2]];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = [$row[2], $row[4] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = ['label' => $row[2], 'value' => $row[0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = [$row[0], trim($row[2])];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row[1]] = ['id' => $row[0], 'name' => strtolower($row[2])];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], $row[3][0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'name' => $row[3][0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], $row[1], $row[3][0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[3][0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[3][0], $row[4] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['label' => $row[3][0], 'value' => $row[0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], trim($row[3][0])];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'name' => strtolower($row[3][0])];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], $row[4] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'name' => $row[4] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], $row[1], $row[4] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[4] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[4] ?? '', $row[4] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['label' => $row[4] ?? '', 'value' => $row[0]];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row[0], trim($row[4] ?? '')];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row[0], 'name' => strtolower($row[4] ?? '')];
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
        'listPair', 'listRecord', 'listTuple', 'listFields', 'listDefault', 'listLabel', 'listTrim', 'listLower',
        'indexPair', 'indexRecord', 'indexTuple', 'indexFields', 'indexDefault', 'indexLabel', 'indexTrim', 'indexLower',
        'codePair', 'codeRecord', 'codeTuple', 'codeFields', 'codeDefault', 'codeLabel', 'codeTrim', 'codeLower',
        'nestedPair', 'nestedRecord', 'nestedTuple', 'nestedFields', 'nestedDefault', 'nestedLabel', 'nestedTrim', 'nestedLower',
        'optionalPair', 'optionalRecord', 'optionalTuple', 'optionalFields', 'optionalDefault', 'optionalLabel', 'optionalTrim', 'optionalLower',
    ];
    foreach ($cases as $case) {
        selectColumns($case, 500);
        $start = hrtime(true);
        $checksum = selectColumns($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
