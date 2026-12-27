<?php
declare(strict_types=1);

function joinNames(string $case, int $n): int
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
    if ($case === 'listPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = 'item:' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'listSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['name'] . '.txt';
            }
            $sum += count($out);
        }
    } else if ($case === 'listWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = '[' . $row['name'] . ']';
            }
            $sum += count($out);
        }
    } else if ($case === 'listPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['code'] . ':' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'listId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['id'] . '-' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'listLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = 'user-' . strtolower($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = trim($row['name']) . '/' . $row['id'];
            }
            $sum += count($out);
        }
    } else if ($case === 'listLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = '/' . $row['code'] . '/' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = 'item:' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = $row['name'] . '.txt';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = '[' . $row['name'] . ']';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = $row['code'] . ':' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = $row['id'] . '-' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = 'user-' . strtolower($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = trim($row['name']) . '/' . $row['id'];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = '/' . $row['code'] . '/' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'codePrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = 'item:' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = $row['name'] . '.txt';
            }
            $sum += count($out);
        }
    } else if ($case === 'codeWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = '[' . $row['name'] . ']';
            }
            $sum += count($out);
        }
    } else if ($case === 'codePair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = $row['code'] . ':' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = $row['id'] . '-' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = 'user-' . strtolower($row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = trim($row['name']) . '/' . $row['id'];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = '/' . $row['code'] . '/' . $row['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = 'item:' . $row['meta']['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['meta']['name'] . '.txt';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = '[' . $row['meta']['name'] . ']';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['code'] . ':' . $row['meta']['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['id'] . '-' . $row['meta']['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = 'user-' . strtolower($row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = trim($row['meta']['name']) . '/' . $row['id'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = '/' . $row['code'] . '/' . $row['meta']['name'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = 'item:' . ($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ($row['alias'] ?? '') . '.txt';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalWrap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = '[' . ($row['alias'] ?? '') . ']';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['code'] . ':' . ($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row['id'] . '-' . ($row['alias'] ?? '');
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = 'user-' . strtolower(($row['alias'] ?? ''));
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = trim(($row['alias'] ?? '')) . '/' . $row['id'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = '/' . $row['code'] . '/' . ($row['alias'] ?? '');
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
        'listPrefix', 'listSuffix', 'listWrap', 'listPair', 'listId', 'listLower', 'listTrim', 'listLink',
        'indexPrefix', 'indexSuffix', 'indexWrap', 'indexPair', 'indexId', 'indexLower', 'indexTrim', 'indexLink',
        'codePrefix', 'codeSuffix', 'codeWrap', 'codePair', 'codeId', 'codeLower', 'codeTrim', 'codeLink',
        'nestedPrefix', 'nestedSuffix', 'nestedWrap', 'nestedPair', 'nestedId', 'nestedLower', 'nestedTrim', 'nestedLink',
        'optionalPrefix', 'optionalSuffix', 'optionalWrap', 'optionalPair', 'optionalId', 'optionalLower', 'optionalTrim', 'optionalLink',
    ];
    foreach ($cases as $case) {
        joinNames($case, 500);
        $start = hrtime(true);
        $checksum = joinNames($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
