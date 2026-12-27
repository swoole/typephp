<?php
declare(strict_types=1);

function projectNames(string $case, int $n): int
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
    if ($case === 'listPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'listRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'name' => $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'listTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], $row['code'], $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'listFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'listDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['name'], $row['alias'] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'listLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['label' => $row['name'], 'value' => $row['id']];
            }
            $sum += count($out);
        }
    } else if ($case === 'listTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], trim($row['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'name' => strtolower($row['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = [$row['id'], $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ['id' => $row['id'], 'name' => $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = [$row['id'], $row['code'], $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = [$row['name'], $row['alias'] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ['label' => $row['name'], 'value' => $row['id']];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = [$row['id'], trim($row['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ['id' => $row['id'], 'name' => strtolower($row['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'codePair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = [$row['id'], $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = ['id' => $row['id'], 'name' => $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = [$row['id'], $row['code'], $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = [$row['name'], $row['alias'] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = ['label' => $row['name'], 'value' => $row['id']];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = [$row['id'], trim($row['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = ['id' => $row['id'], 'name' => strtolower($row['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], $row['meta']['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'name' => $row['meta']['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], $row['code'], $row['meta']['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['meta']['name']];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['meta']['name'], $row['alias'] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['label' => $row['meta']['name'], 'value' => $row['id']];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], trim($row['meta']['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'name' => strtolower($row['meta']['name'])];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], $row['alias'] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'name' => $row['alias'] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTuple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], $row['code'], $row['alias'] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['alias'] ?? ''];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['alias'] ?? '', $row['alias'] ?? 'unknown'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['label' => $row['alias'] ?? '', 'value' => $row['id']];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = [$row['id'], trim($row['alias'] ?? '')];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => $row['id'], 'name' => strtolower($row['alias'] ?? '')];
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
        projectNames($case, 500);
        $start = hrtime(true);
        $checksum = projectNames($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
