<?php
declare(strict_types=1);

function assocFilters(string $case, int $n): int
{
    $rows = [];
    $defaults = ['limit' => '20', 'mode' => 'list', 'color' => 'blue'];
    $flags = ['read' => true, 'edit' => false, 'write' => null];
    for ($i = 0; $i < 64; ++$i) {
        $new = ['limit' => $i % 3 ? 20 : 40, 'mode' => $i % 2 ? 'list' : 'grid', 'page' => $i + 1];
        $old = ['limit' => $i % 5 ? '20' : '040', 'mode' => 'list', 'page' => 1, 'debug' => 'off'];
        $row = [
            'new' => $new, 'old' => $old, 'meta' => ['prefs' => $new],
            'perms' => ['read' => $i % 3 ? true : false, 'edit' => $i % 4 ? 1 : '', 'write' => $i % 2 ? null : '0'],
            'ids' => [$i, 2, 1, $i % 7], 'saved' => [0, $i % 3 ? '2' : '02', 1],
        ];
        if ($i % 3) {
            $row['options'] = $i % 5 ? $new : null;
        }
        if ($i % 4) {
            $row['previous'] = $old;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'copy_diff_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_assoc($r['new'], $r['old']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_assoc($r['new'], $r['old'])));
            }
        }
    } else if ($case === 'has_diff_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff_assoc($r['new'], $r['old'])['limit']);
            }
        }
    } else if ($case === 'read_diff_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_diff_assoc($r['new'], $r['old'])['limit'] ?? -1);
            }
        }
    } else if ($case === 'copy_diff_flags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_assoc($r['perms'], $flags);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_flags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_assoc($r['perms'], $flags)));
            }
        }
    } else if ($case === 'has_diff_flags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff_assoc($r['perms'], $flags)['write']);
            }
        }
    } else if ($case === 'copy_values_diff_flags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_diff_assoc($r['perms'], $flags));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_assoc($r['meta']['prefs'], $defaults);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_assoc($r['meta']['prefs'], $defaults)));
            }
        }
    } else if ($case === 'has_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff_assoc($r['meta']['prefs'], $defaults)['mode']);
            }
        }
    } else if ($case === 'copy_values_diff_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_diff_assoc($r['meta']['prefs'], $defaults));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_diff_optional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_assoc($r['options'] ?? [], $r['previous'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_assoc($r['options'] ?? [], $r['previous'] ?? [])));
            }
        }
    } else if ($case === 'has_diff_optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit']);
            }
        }
    } else if ($case === 'read_diff_optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_diff_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit'] ?? -1);
            }
        }
    } else if ($case === 'copy_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_diff_assoc($r['ids'], $r['saved']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_diff_assoc($r['ids'], $r['saved'])));
            }
        }
    } else if ($case === 'has_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_diff_assoc($r['ids'], $r['saved'])[1]);
            }
        }
    } else if ($case === 'read_values_diff_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values(array_diff_assoc($r['ids'], $r['saved']))[0] ?? -1);
            }
        }
    } else if ($case === 'copy_intersect_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_assoc($r['new'], $r['old']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_assoc($r['new'], $r['old'])));
            }
        }
    } else if ($case === 'has_intersect_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect_assoc($r['new'], $r['old'])['limit']);
            }
        }
    } else if ($case === 'read_intersect_prefs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_intersect_assoc($r['new'], $r['old'])['limit'] ?? -1);
            }
        }
    } else if ($case === 'copy_intersect_flags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_assoc($r['perms'], $flags);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_flags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_assoc($r['perms'], $flags)));
            }
        }
    } else if ($case === 'has_intersect_flags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect_assoc($r['perms'], $flags)['write']);
            }
        }
    } else if ($case === 'copy_values_intersect_flags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_intersect_assoc($r['perms'], $flags));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_assoc($r['meta']['prefs'], $defaults);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_assoc($r['meta']['prefs'], $defaults)));
            }
        }
    } else if ($case === 'has_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect_assoc($r['meta']['prefs'], $defaults)['mode']);
            }
        }
    } else if ($case === 'copy_values_intersect_nested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_values(array_intersect_assoc($r['meta']['prefs'], $defaults));
            }
            $sum += count($out);
        }
    } else if ($case === 'copy_intersect_optional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? []);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? [])));
            }
        }
    } else if ($case === 'has_intersect_optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit']);
            }
        }
    } else if ($case === 'read_intersect_optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit'] ?? -1);
            }
        }
    } else if ($case === 'copy_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $r) {
                $out[] = array_intersect_assoc($r['ids'], $r['saved']);
            }
            $sum += count($out);
        }
    } else if ($case === 'count_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (count(array_intersect_assoc($r['ids'], $r['saved'])));
            }
        }
    } else if ($case === 'has_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) isset(array_intersect_assoc($r['ids'], $r['saved'])[1]);
            }
        }
    } else if ($case === 'read_values_intersect_ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (array_values(array_intersect_assoc($r['ids'], $r['saved']))[0] ?? -1);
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
        'copy_diff_prefs', 'count_diff_prefs', 'has_diff_prefs', 'read_diff_prefs', 'copy_diff_flags', 'count_diff_flags', 'has_diff_flags', 'copy_values_diff_flags',
        'copy_diff_nested', 'count_diff_nested', 'has_diff_nested', 'copy_values_diff_nested', 'copy_diff_optional', 'count_diff_optional', 'has_diff_optional', 'read_diff_optional',
        'copy_diff_ids', 'count_diff_ids', 'has_diff_ids', 'read_values_diff_ids', 'copy_intersect_prefs', 'count_intersect_prefs', 'has_intersect_prefs', 'read_intersect_prefs',
        'copy_intersect_flags', 'count_intersect_flags', 'has_intersect_flags', 'copy_values_intersect_flags', 'copy_intersect_nested', 'count_intersect_nested', 'has_intersect_nested', 'copy_values_intersect_nested',
        'copy_intersect_optional', 'count_intersect_optional', 'has_intersect_optional', 'read_intersect_optional', 'copy_intersect_ids', 'count_intersect_ids', 'has_intersect_ids', 'read_values_intersect_ids',
    ];
    foreach ($cases as $case) {
        assocFilters($case, 128);
        $start = hrtime(true);
        $checksum = assocFilters($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
