<?php
declare(strict_types=1);

function valueSets(string $case, int $n): int
{
    $rows = [];
    $ids = [[1, 2, 4, 1], [3], [0, 1, 5, 8, 2, 4], [2, 2], [], [8, 7], [0, -1, 2, 1], [1, 3, 3]];
    $tags = [
        ['red', 'blue', 'red'], ['02', 2, '2', 'green'], ['blue', 'green', 'red', '2'],
        ['red', 'red'], [], ['blue'], ['green', '2', 'red'], ['02', 'red', 'blue', '2', 'red'],
    ];
    for ($i = 0; $i < 64; ++$i) {
        $list = $ids[$i % 8];
        $names = $tags[$i % 8];
        $row = [
            'ids' => $list, 'tags' => $names, 'meta' => ['tags' => $names],
            'labels' => ['start' => 'red', 4 => $i % 5, 'end' => $i % 2 ? 'red' : 'blue'],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $list : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copy_flip_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_flip($r['ids']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_flip_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_flip($r['ids'])));
            }
        }
    } else if ($case === 'has_flip_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_flip($r['ids'])[2]);
            }
        }
    } else if ($case === 'copy_freq_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_count_values($r['ids']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_freq_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_count_values($r['ids'])));
            }
        }
    } else if ($case === 'has_freq_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_count_values($r['ids'])[2]);
            }
        }
    } else if ($case === 'read_freq_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_count_values($r['ids'])[2] ?? -1);
            }
        }
    } else if ($case === 'copy_fill_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_fill_keys($r['ids'], 1);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_fill_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_fill_keys($r['ids'], 1)));
            }
        }
    } else if ($case === 'has_fill_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_fill_keys($r['ids'], 1)[2]);
            }
        }
    } else if ($case === 'copy_flip_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_flip($r['labels']);
            }
            $sum += count($out);
        }
    } else if ($case === 'has_flip_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_flip($r['tags'])['red']);
            }
        }
    } else if ($case === 'read_flip_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_flip($r['tags'])['red'] ?? -1);
            }
        }
    } else if ($case === 'copy_freq_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_count_values($r['labels']);
            }
            $sum += count($out);
        }
    } else if ($case === 'has_freq_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_count_values($r['tags'])['red']);
            }
        }
    } else if ($case === 'read_freq_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_count_values($r['tags'])['red'] ?? -1);
            }
        }
    } else if ($case === 'copy_fill_tags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_fill_keys($r['tags'], true);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_fill_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_fill_keys($r['tags'], true)));
            }
        }
    } else if ($case === 'has_fill_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_fill_keys($r['tags'], true)['red']);
            }
        }
    } else if ($case === 'read_fill_tags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_fill_keys($r['tags'], true)['red'] ?? -1);
            }
        }
    } else if ($case === 'count_flip_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_flip($r['meta']['tags'])));
            }
        }
    } else if ($case === 'has_flip_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_flip($r['meta']['tags'])['blue']);
            }
        }
    } else if ($case === 'read_flip_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_flip($r['meta']['tags'])['blue'] ?? -1);
            }
        }
    } else if ($case === 'copy_freq_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_count_values($r['meta']['tags']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_freq_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_count_values($r['meta']['tags'])));
            }
        }
    } else if ($case === 'read_freq_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_count_values($r['meta']['tags'])['blue'] ?? -1);
            }
        }
    } else if ($case === 'count_fill_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_fill_keys($r['meta']['tags'], 1)));
            }
        }
    } else if ($case === 'read_fill_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_fill_keys($r['meta']['tags'], 1)['blue'] ?? -1);
            }
        }
    } else if ($case === 'copy_flip_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_flip($r['extra'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_flip_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_flip($r['extra'] ?? [])));
            }
        }
    } else if ($case === 'has_flip_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_flip($r['extra'] ?? [])[1]);
            }
        }
    } else if ($case === 'read_flip_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_flip($r['extra'] ?? [])[1] ?? -1);
            }
        }
    } else if ($case === 'copy_freq_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_count_values($r['extra'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_freq_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_count_values($r['extra'] ?? [])));
            }
        }
    } else if ($case === 'has_freq_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_count_values($r['extra'] ?? [])[1]);
            }
        }
    } else if ($case === 'read_freq_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_count_values($r['extra'] ?? [])[1] ?? -1);
            }
        }
    } else if ($case === 'copy_fill_extra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_fill_keys($r['extra'] ?? [], 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_fill_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_fill_keys($r['extra'] ?? [], 0)));
            }
        }
    } else if ($case === 'has_fill_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_fill_keys($r['extra'] ?? [], 0)[1]);
            }
        }
    } else if ($case === 'read_fill_extra') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_fill_keys($r['extra'] ?? [], 0)[1] ?? -1);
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
        'copy_flip_ids', 'count_flip_ids', 'has_flip_ids', 'copy_freq_ids', 'count_freq_ids', 'has_freq_ids', 'read_freq_ids', 'copy_fill_ids',
        'count_fill_ids', 'has_fill_ids', 'copy_flip_tags', 'has_flip_tags', 'read_flip_tags', 'copy_freq_tags', 'has_freq_tags', 'read_freq_tags',
        'copy_fill_tags', 'count_fill_tags', 'has_fill_tags', 'read_fill_tags', 'count_flip_nested', 'has_flip_nested', 'read_flip_nested', 'copy_freq_nested',
        'count_freq_nested', 'read_freq_nested', 'count_fill_nested', 'read_fill_nested', 'copy_flip_extra', 'count_flip_extra', 'has_flip_extra', 'read_flip_extra',
        'copy_freq_extra', 'count_freq_extra', 'has_freq_extra', 'read_freq_extra', 'copy_fill_extra', 'count_fill_extra', 'has_fill_extra', 'read_fill_extra',
    ];
    foreach ($cases as $case) {
        valueSets($case, 128);
        $start = hrtime(true);
        $checksum = valueSets($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
