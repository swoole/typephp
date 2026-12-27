<?php
declare(strict_types=1);

function groupStats(string $case, int $n): int
{
    $rows = [];
    $labels = ['north', 'south', 'west', 'east', 'central', 'local', 'remote', 'other'];
    for ($i = 0; $i < 64; ++$i) {
        $id = ($i * 5 + intdiv($i, 7)) % 8;
        $name = $labels[$id];
        $rows[] = [
            'id' => $id, 'group' => $name, 'digit' => (string)$id,
            'qty' => $i % 9 + 1, 'meta' => ['group' => $name],
            'tag' => $i % 5 ? $name : null,
        ];
    }
    $sum = 0;
    $out = [];
    if ($case === 'groupCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] = ($out[$row['group']]['sum'] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'groupSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] = ($out[$row['group']]['sum'] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'groupSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] = ($out[$row['group']]['sum'] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'groupIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']][0] = ($out[$row['group']][0] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'groupInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] ??= 0;
                $out[$row['group']]['sum']++;
            }
            $sum += count($out);
        }
    } else if ($case === 'groupDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] ??= 0;
                $out[$row['group']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'groupCreate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] ??= ['sum' => 0];
                $out[$row['group']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] = ($out[$row['id']]['sum'] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'slotSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] = ($out[$row['id']]['sum'] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] = ($out[$row['id']]['sum'] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']][0] = ($out[$row['id']][0] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] ??= 0;
                $out[$row['id']]['sum']++;
            }
            $sum += count($out);
        }
    } else if ($case === 'slotDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] ??= 0;
                $out[$row['id']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotCreate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] ??= ['sum' => 0];
                $out[$row['id']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] = ($out[$row['digit']]['sum'] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'digitSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] = ($out[$row['digit']]['sum'] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] = ($out[$row['digit']]['sum'] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']][0] = ($out[$row['digit']][0] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] ??= 0;
                $out[$row['digit']]['sum']++;
            }
            $sum += count($out);
        }
    } else if ($case === 'digitDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] ??= 0;
                $out[$row['digit']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitCreate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] ??= ['sum' => 0];
                $out[$row['digit']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] = ($out[$row['meta']['group']]['sum'] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] = ($out[$row['meta']['group']]['sum'] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] = ($out[$row['meta']['group']]['sum'] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']][0] = ($out[$row['meta']['group']][0] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] ??= 0;
                $out[$row['meta']['group']]['sum']++;
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] ??= 0;
                $out[$row['meta']['group']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedCreate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] ??= ['sum' => 0];
                $out[$row['meta']['group']]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] = ($out[$row['tag'] ?? 'other']['sum'] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] = ($out[$row['tag'] ?? 'other']['sum'] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] = ($out[$row['tag'] ?? 'other']['sum'] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'][0] = ($out[$row['tag'] ?? 'other'][0] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] ??= 0;
                $out[$row['tag'] ?? 'other']['sum']++;
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] ??= 0;
                $out[$row['tag'] ?? 'other']['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalCreate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] ??= ['sum' => 0];
                $out[$row['tag'] ?? 'other']['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'localCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['sum'] = ($out[$key]['sum'] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'localSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['sum'] = ($out[$key]['sum'] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'localInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['sum'] ??= 0;
                $out[$key]['sum']++;
            }
            $sum += count($out);
        }
    } else if ($case === 'localDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['sum'] ??= 0;
                $out[$key]['sum'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'localCreate') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] ??= ['sum' => 0];
                $out[$key]['sum'] += $row['qty'];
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
        'groupCount', 'groupSum', 'groupSub', 'groupIndex', 'groupInit', 'groupDefault', 'groupCreate', 'slotCount',
        'slotSum', 'slotSub', 'slotIndex', 'slotInit', 'slotDefault', 'slotCreate', 'digitCount', 'digitSum',
        'digitSub', 'digitIndex', 'digitInit', 'digitDefault', 'digitCreate', 'nestedCount', 'nestedSum', 'nestedSub',
        'nestedIndex', 'nestedInit', 'nestedDefault', 'nestedCreate', 'optionalCount', 'optionalSum', 'optionalSub', 'optionalIndex',
        'optionalInit', 'optionalDefault', 'optionalCreate', 'localCount', 'localSum', 'localInit', 'localDefault', 'localCreate',
    ];
    foreach ($cases as $case) {
        groupStats($case, 500);
        $start = hrtime(true);
        $checksum = groupStats($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
