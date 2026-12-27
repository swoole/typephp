<?php
declare(strict_types=1);

function formatNames(string $case, int $n): int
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
    if ($case === 'listTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "user:{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'listPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "/{$row['code']}/{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'listId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "{$row['id']}-{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'listLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "{$row['name']} (#{$row['id']})";
            }
            $sum += count($out);
        }
    } else if ($case === 'listText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('item:%s', $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('%s:%s', $row['code'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('%04d-%s', $row['id'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'listReorder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('%2$s:%1$d', $row['id'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "user:{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'indexPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "/{$row['code']}/{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'indexId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "{$row['id']}-{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "{$row['name']} (#{$row['id']})";
            }
            $sum += count($out);
        }
    } else if ($case === 'indexText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('item:%s', $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('%s:%s', $row['code'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('%04d-%s', $row['id'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'indexReorder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('%2$s:%1$d', $row['id'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = "user:{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'codePath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = "/{$row['code']}/{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'codeId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = "{$row['id']}-{$row['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = "{$row['name']} (#{$row['id']})";
            }
            $sum += count($out);
        }
    } else if ($case === 'codeText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = sprintf('item:%s', $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codePair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = sprintf('%s:%s', $row['code'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = sprintf('%04d-%s', $row['id'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'codeReorder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = sprintf('%2$s:%1$d', $row['id'], $row['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "user:{$row['meta']['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "/{$row['code']}/{$row['meta']['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "{$row['id']}-{$row['meta']['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = "{$row['meta']['name']} (#{$row['id']})";
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('item:%s', $row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('%s:%s', $row['code'], $row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('%04d-%s', $row['id'], $row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedReorder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = sprintf('%2$s:%1$d', $row['id'], $row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'detailTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "user:{$row['meta']['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'detailPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "/{$row['code']}/{$row['meta']['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'detailId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "{$row['id']}-{$row['meta']['name']}";
            }
            $sum += count($out);
        }
    } else if ($case === 'detailLink') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = "{$row['meta']['name']} (#{$row['id']})";
            }
            $sum += count($out);
        }
    } else if ($case === 'detailText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('item:%s', $row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'detailPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('%s:%s', $row['code'], $row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'detailNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('%04d-%s', $row['id'], $row['meta']['name']);
            }
            $sum += count($out);
        }
    } else if ($case === 'detailReorder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = sprintf('%2$s:%1$d', $row['id'], $row['meta']['name']);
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
        'listTag', 'listPath', 'listId', 'listLink', 'listText', 'listPair', 'listNumber', 'listReorder',
        'indexTag', 'indexPath', 'indexId', 'indexLink', 'indexText', 'indexPair', 'indexNumber', 'indexReorder',
        'codeTag', 'codePath', 'codeId', 'codeLink', 'codeText', 'codePair', 'codeNumber', 'codeReorder',
        'nestedTag', 'nestedPath', 'nestedId', 'nestedLink', 'nestedText', 'nestedPair', 'nestedNumber', 'nestedReorder',
        'detailTag', 'detailPath', 'detailId', 'detailLink', 'detailText', 'detailPair', 'detailNumber', 'detailReorder',
    ];
    foreach ($cases as $case) {
        formatNames($case, 500);
        $start = hrtime(true);
        $checksum = formatNames($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
