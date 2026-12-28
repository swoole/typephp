<?php
declare(strict_types=1);

function valueFilters(string $case, int $n): int
{
    $rows = [];
    $ids = [[1, 2, 4, 1], [3], [0, 1, 5, 1, 2, 4], [2, 2], [], [8, 7], [0, -1, 2, 1], [1, 33, 1]];
    $tags = [
        ['red', 'blue', 'red'], ['02', 2, '2', 'green'], ['blue', 'green', 'red', '2'],
        ['red', 'red'], [], ['blue'], ['green', 'green', 'red'], ['02', 'red', 'blue', '2', 'red'],
    ];
    $allowed = ['blue', 'red', '2'];
    for ($i = 0; $i < 64; ++$i) {
        $list = $ids[$i % 8];
        $names = $tags[$i % 8];
        $row = [
            'ids' => $list, 'tags' => $names, 'meta' => ['ids' => $list],
            'mask' => $ids[($i + 3) % 8], 'colors' => $tags[($i + 5) % 8],
            'labels' => ['start' => 'red', 4 => $i % 5, 'end' => $i % 2 ? 'red' : 'blue'],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $list : null;
        }
        if ($i % 4) {
            $row['other'] = $ids[($i + 2) % 8];
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copy_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff($r['ids'], $r['mask']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff($r['ids'], $r['mask'])));
            }
        }
    } else if ($case === 'has_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff($r['ids'], $r['mask'])[1]);
            }
        }
    } else if ($case === 'read_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_diff($r['ids'], $r['mask'])[1] ?? -1);
            }
        }
    } else if ($case === 'copy_diff_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff($r['tags'], $allowed);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff($r['tags'], $allowed)));
            }
        }
    } else if ($case === 'has_diff_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff($r['tags'], $allowed)[2]);
            }
        }
    } else if ($case === 'copy_values_diff_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_diff($r['tags'], $allowed));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff($r['meta']['ids'], $r['mask']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff($r['meta']['ids'], $r['mask'])));
            }
        }
    } else if ($case === 'has_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff($r['meta']['ids'], $r['mask'])[0]);
            }
        }
    } else if ($case === 'read_values_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values(array_diff($r['meta']['ids'], $r['mask']))[0] ?? -1);
            }
        }
    } else if ($case === 'copy_diff_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff($r['extra'] ?? [], $r['other'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff($r['extra'] ?? [], $r['other'] ?? [])));
            }
        }
    } else if ($case === 'has_diff_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff($r['extra'] ?? [], $r['other'] ?? [])[1]);
            }
        }
    } else if ($case === 'read_diff_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_diff($r['extra'] ?? [], $r['other'] ?? [])[1] ?? -1);
            }
        }
    } else if ($case === 'copy_diff_labels') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff($r['labels'], $r['colors']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff($r['labels'], $r['colors'])));
            }
        }
    } else if ($case === 'has_diff_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff($r['labels'], $r['colors'])['end']);
            }
        }
    } else if ($case === 'copy_values_diff_labels') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_diff($r['labels'], $r['colors']));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect($r['ids'], $r['mask']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect($r['ids'], $r['mask'])));
            }
        }
    } else if ($case === 'has_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect($r['ids'], $r['mask'])[1]);
            }
        }
    } else if ($case === 'read_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_intersect($r['ids'], $r['mask'])[1] ?? -1);
            }
        }
    } else if ($case === 'copy_intersect_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect($r['tags'], $allowed);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect($r['tags'], $allowed)));
            }
        }
    } else if ($case === 'has_intersect_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect($r['tags'], $allowed)[2]);
            }
        }
    } else if ($case === 'copy_values_intersect_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_intersect($r['tags'], $allowed));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect($r['meta']['ids'], $r['mask']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect($r['meta']['ids'], $r['mask'])));
            }
        }
    } else if ($case === 'has_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect($r['meta']['ids'], $r['mask'])[0]);
            }
        }
    } else if ($case === 'read_values_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values(array_intersect($r['meta']['ids'], $r['mask']))[0] ?? -1);
            }
        }
    } else if ($case === 'copy_intersect_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect($r['extra'] ?? [], $r['other'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect($r['extra'] ?? [], $r['other'] ?? [])));
            }
        }
    } else if ($case === 'has_intersect_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect($r['extra'] ?? [], $r['other'] ?? [])[1]);
            }
        }
    } else if ($case === 'read_intersect_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_intersect($r['extra'] ?? [], $r['other'] ?? [])[1] ?? -1);
            }
        }
    } else if ($case === 'copy_intersect_labels') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect($r['labels'], $r['colors']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect($r['labels'], $r['colors'])));
            }
        }
    } else if ($case === 'has_intersect_labels') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect($r['labels'], $r['colors'])['end']);
            }
        }
    } else if ($case === 'copy_values_intersect_labels') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_intersect($r['labels'], $r['colors']));
            }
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
        'copy_diff_ids', 'count_diff_ids', 'has_diff_ids', 'read_diff_ids', 'copy_diff_tags', 'count_diff_tags', 'has_diff_tags', 'copy_values_diff_tags',
        'copy_diff_nested', 'count_diff_nested', 'has_diff_nested', 'read_values_diff_nested', 'copy_diff_extra', 'count_diff_extra', 'has_diff_extra', 'read_diff_extra',
        'copy_diff_labels', 'count_diff_labels', 'has_diff_labels', 'copy_values_diff_labels', 'copy_intersect_ids', 'count_intersect_ids', 'has_intersect_ids', 'read_intersect_ids',
        'copy_intersect_tags', 'count_intersect_tags', 'has_intersect_tags', 'copy_values_intersect_tags', 'copy_intersect_nested', 'count_intersect_nested', 'has_intersect_nested', 'read_values_intersect_nested',
        'copy_intersect_extra', 'count_intersect_extra', 'has_intersect_extra', 'read_intersect_extra', 'copy_intersect_labels', 'count_intersect_labels', 'has_intersect_labels', 'copy_values_intersect_labels',
    ];
    foreach ($cases as $case) {
        valueFilters($case, 128);
        $start = hrtime(true);
        $checksum = valueFilters($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
