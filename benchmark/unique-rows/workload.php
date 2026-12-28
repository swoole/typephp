<?php
declare(strict_types=1);

function uniqueRows(string $case, int $n): int
{
    $rows = [];
    $ids = [[1, 2, 4, 1], [3], [0, 1, 5, 1, 2, 4], [2, 2], [], [8, 7], [0, -1, 2, 1], [1, 33, 1]];
    $tags = [
        ['red', 'blue', 'red'], ['02', 2, '2', 'green'], ['blue', 'green', 'red', '2'],
        ['red', 'red'], [], ['blue'], ['green', 'green', 'red'], ['02', 'red', 'blue', '2', 'red'],
    ];
    for ($i = 0; $i < 64; ++$i) {
        $list = $ids[$i % 8];
        $names = $tags[$i % 8];
        $row = [
            'ids' => $list, 'tags' => $names, 'meta' => ['ids' => $list],
            'labels' => ['start' => 'red', 4 => $i % 5, 'end' => $i % 2 ? 'red' : 'blue'],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $list : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copy_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_unique($r['ids']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_values_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_unique($r['ids']));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_keys_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_keys(array_unique($r['ids']));
            }
            $sum += count($out);
        }
    } else if ($case === 'count_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_unique($r['ids'])));
            }
        }
    } else if ($case === 'has_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_unique($r['ids'])[1]);
            }
        }
    } else if ($case === 'has_values_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_values(array_unique($r['ids']))[2]);
            }
        }
    } else if ($case === 'read_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_unique($r['ids'])[1] ?? -1);
            }
        }
    } else if ($case === 'read_values_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values(array_unique($r['ids']))[1] ?? -1);
            }
        }
    } else if ($case === 'copy_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_unique($r['tags']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_values_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_unique($r['tags']));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_keys_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_keys(array_unique($r['tags']));
            }
            $sum += count($out);
        }
    } else if ($case === 'count_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_unique($r['tags'])));
            }
        }
    } else if ($case === 'has_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_unique($r['tags'])[2]);
            }
        }
    } else if ($case === 'has_values_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_values(array_unique($r['tags']))[2]);
            }
        }
    } else if ($case === 'size_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (strlen(array_unique($r['tags'])[0] ?? ''));
            }
        }
    } else if ($case === 'size_values_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_values(array_unique($r['tags']))));
            }
        }
    } else if ($case === 'copy_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_unique($r['meta']['ids']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_values_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_unique($r['meta']['ids']));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_keys_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_keys(array_unique($r['meta']['ids']));
            }
            $sum += count($out);
        }
    } else if ($case === 'count_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_unique($r['meta']['ids'])));
            }
        }
    } else if ($case === 'has_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_unique($r['meta']['ids'])[3]);
            }
        }
    } else if ($case === 'has_values_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_values(array_unique($r['meta']['ids']))[2]);
            }
        }
    } else if ($case === 'read_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_unique($r['meta']['ids'])[3] ?? -1);
            }
        }
    } else if ($case === 'read_values_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values(array_unique($r['meta']['ids']))[1] ?? -1);
            }
        }
    } else if ($case === 'copy_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_unique($r['extra'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_values_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_unique($r['extra'] ?? []));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_keys_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_keys(array_unique($r['extra'] ?? []));
            }
            $sum += count($out);
        }
    } else if ($case === 'count_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_unique($r['extra'] ?? [])));
            }
        }
    } else if ($case === 'has_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_unique($r['extra'] ?? [])[2]);
            }
        }
    } else if ($case === 'has_values_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_values(array_unique($r['extra'] ?? []))[2]);
            }
        }
    } else if ($case === 'read_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_unique($r['extra'] ?? [])[2] ?? -1);
            }
        }
    } else if ($case === 'read_values_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values(array_unique($r['extra'] ?? []))[1] ?? -1);
            }
        }
    } else if ($case === 'copy_labels') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_unique($r['labels']);
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_values_labels') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_unique($r['labels']));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_keys_labels') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_keys(array_unique($r['labels']));
            }
            $sum += count($out);
        }
    } else if ($case === 'count_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_unique($r['labels'])));
            }
        }
    } else if ($case === 'has_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_unique($r['labels'])['end']);
            }
        }
    } else if ($case === 'has_values_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_values(array_unique($r['labels']))[2]);
            }
        }
    } else if ($case === 'size_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (strlen(array_unique($r['labels'])['end'] ?? ''));
            }
        }
    } else if ($case === 'size_values_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_values(array_unique($r['labels']))));
            }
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
        'copy_ids', 'copy_values_ids', 'copy_keys_ids', 'count_ids', 'has_ids', 'has_values_ids', 'read_ids', 'read_values_ids',
        'copy_tags', 'copy_values_tags', 'copy_keys_tags', 'count_tags', 'has_tags', 'has_values_tags', 'size_tags', 'size_values_tags',
        'copy_nested', 'copy_values_nested', 'copy_keys_nested', 'count_nested', 'has_nested', 'has_values_nested', 'read_nested', 'read_values_nested',
        'copy_extra', 'copy_values_extra', 'copy_keys_extra', 'count_extra', 'has_extra', 'has_values_extra', 'read_extra', 'read_values_extra',
        'copy_labels', 'copy_values_labels', 'copy_keys_labels', 'count_labels', 'has_labels', 'has_values_labels', 'size_labels', 'size_values_labels',
    ];
    foreach ($cases as $case) {
        uniqueRows($case, 128);
        $start = hrtime(true);
        $checksum = uniqueRows($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
