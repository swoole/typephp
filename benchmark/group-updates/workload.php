<?php
declare(strict_types=1);

function updateGroups(string $case, int $n): int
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
    $step = 3;
    $empty = ['count' => 0, 'sum' => 0];
    $names = array_fill_keys($labels, $empty);
    $ids = array_fill(0, 8, $empty);
    if ($case === 'groupPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]['count']++;
            }
        }
    } else if ($case === 'groupDec') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                --$out[$row['group']]['count'];
            }
        }
    } else if ($case === 'groupAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] += 1;
            }
        }
    } else if ($case === 'groupStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] -= $step;
            }
        }
    } else if ($case === 'groupSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'groupFallback') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]['sum'] += ($row['qty'] ?? 0);
            }
        }
    } else if ($case === 'groupBoth') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]['count']++;
                $out[$row['group']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'slotPost') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]['count']++;
            }
        }
    } else if ($case === 'slotDec') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                --$out[$row['id']]['count'];
            }
        }
    } else if ($case === 'slotAdd') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] += 1;
            }
        }
    } else if ($case === 'slotStep') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] -= $step;
            }
        }
    } else if ($case === 'slotSum') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'slotFallback') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]['sum'] += ($row['qty'] ?? 0);
            }
        }
    } else if ($case === 'slotBoth') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]['count']++;
                $out[$row['id']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'digitPost') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]['count']++;
            }
        }
    } else if ($case === 'digitDec') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                --$out[$row['digit']]['count'];
            }
        }
    } else if ($case === 'digitAdd') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] += 1;
            }
        }
    } else if ($case === 'digitStep') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] -= $step;
            }
        }
    } else if ($case === 'digitSum') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'digitFallback') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]['sum'] += ($row['qty'] ?? 0);
            }
        }
    } else if ($case === 'digitBoth') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]['count']++;
                $out[$row['digit']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'nestedPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['count']++;
            }
        }
    } else if ($case === 'nestedDec') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                --$out[$row['meta']['group']]['count'];
            }
        }
    } else if ($case === 'nestedAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] += 1;
            }
        }
    } else if ($case === 'nestedStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] -= $step;
            }
        }
    } else if ($case === 'nestedSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'nestedFallback') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['sum'] += ($row['qty'] ?? 0);
            }
        }
    } else if ($case === 'nestedBoth') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]['count']++;
                $out[$row['meta']['group']]['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'optionalPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['count']++;
            }
        }
    } else if ($case === 'optionalDec') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                --$out[$row['tag'] ?? 'other']['count'];
            }
        }
    } else if ($case === 'optionalAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] += 1;
            }
        }
    } else if ($case === 'optionalStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] -= $step;
            }
        }
    } else if ($case === 'optionalSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'optionalFallback') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['sum'] += ($row['qty'] ?? 0);
            }
        }
    } else if ($case === 'optionalBoth') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']['count']++;
                $out[$row['tag'] ?? 'other']['sum'] += $row['qty'];
            }
        }
    } else if ($case === 'localPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['count']++;
            }
        }
    } else if ($case === 'localAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['sum'] += 1;
            }
        }
    } else if ($case === 'localStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['sum'] -= $step;
            }
        }
    } else if ($case === 'localFallback') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['sum'] += ($row['qty'] ?? 0);
            }
        }
    } else if ($case === 'localBoth') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]['count']++;
                $out[$key]['sum'] += $row['qty'];
            }
        }
    } else {
        return -1;
    }
    return crc32(json_encode($out));
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'groupPost', 'groupDec', 'groupAdd', 'groupStep', 'groupSum', 'groupFallback', 'groupBoth', 'slotPost',
        'slotDec', 'slotAdd', 'slotStep', 'slotSum', 'slotFallback', 'slotBoth', 'digitPost', 'digitDec',
        'digitAdd', 'digitStep', 'digitSum', 'digitFallback', 'digitBoth', 'nestedPost', 'nestedDec', 'nestedAdd',
        'nestedStep', 'nestedSum', 'nestedFallback', 'nestedBoth', 'optionalPost', 'optionalDec', 'optionalAdd', 'optionalStep',
        'optionalSum', 'optionalFallback', 'optionalBoth', 'localPost', 'localAdd', 'localStep', 'localFallback', 'localBoth',
    ];
    foreach ($cases as $case) {
        updateGroups($case, 500);
        $start = hrtime(true);
        $checksum = updateGroups($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
