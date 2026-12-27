<?php
declare(strict_types=1);

function groupTotals(string $case, int $n): int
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
    $names = array_fill_keys($labels, 0);
    $names['total'] = 0;
    $ids = array_fill(0, 8, 0);
    if ($case === 'groupPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]++;
            }
        }
    } else if ($case === 'groupPre') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                ++$out[$row['group']];
            }
        }
    } else if ($case === 'groupDec') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']]--;
            }
        }
    } else if ($case === 'groupAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']] += 1;
            }
        }
    } else if ($case === 'groupStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']] -= $step;
            }
        }
    } else if ($case === 'groupSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']] += $row['qty'];
            }
        }
    } else if ($case === 'groupSub') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['group']] -= $row['qty'];
            }
        }
    } else if ($case === 'slotPost') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]++;
            }
        }
    } else if ($case === 'slotPre') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                ++$out[$row['id']];
            }
        }
    } else if ($case === 'slotDec') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']]--;
            }
        }
    } else if ($case === 'slotAdd') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']] += 1;
            }
        }
    } else if ($case === 'slotStep') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']] -= $step;
            }
        }
    } else if ($case === 'slotSum') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']] += $row['qty'];
            }
        }
    } else if ($case === 'slotSub') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['id']] -= $row['qty'];
            }
        }
    } else if ($case === 'digitPost') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]++;
            }
        }
    } else if ($case === 'digitPre') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                ++$out[$row['digit']];
            }
        }
    } else if ($case === 'digitDec') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']]--;
            }
        }
    } else if ($case === 'digitAdd') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']] += 1;
            }
        }
    } else if ($case === 'digitStep') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']] -= $step;
            }
        }
    } else if ($case === 'digitSum') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']] += $row['qty'];
            }
        }
    } else if ($case === 'digitSub') {
        $out = $ids;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['digit']] -= $row['qty'];
            }
        }
    } else if ($case === 'nestedPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]++;
            }
        }
    } else if ($case === 'nestedPre') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                ++$out[$row['meta']['group']];
            }
        }
    } else if ($case === 'nestedDec') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']]--;
            }
        }
    } else if ($case === 'nestedAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']] += 1;
            }
        }
    } else if ($case === 'nestedStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']] -= $step;
            }
        }
    } else if ($case === 'nestedSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']] += $row['qty'];
            }
        }
    } else if ($case === 'nestedSub') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['meta']['group']] -= $row['qty'];
            }
        }
    } else if ($case === 'optionalPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']++;
            }
        }
    } else if ($case === 'optionalPre') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                ++$out[$row['tag'] ?? 'other'];
            }
        }
    } else if ($case === 'optionalDec') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other']--;
            }
        }
    } else if ($case === 'optionalAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] += 1;
            }
        }
    } else if ($case === 'optionalStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] -= $step;
            }
        }
    } else if ($case === 'optionalSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] += $row['qty'];
            }
        }
    } else if ($case === 'optionalSub') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] -= $row['qty'];
            }
        }
    } else if ($case === 'localPost') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key]++;
            }
        }
    } else if ($case === 'localAdd') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] += 1;
            }
        }
    } else if ($case === 'localStep') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] -= $step;
            }
        }
    } else if ($case === 'localSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] += $row['qty'];
            }
        }
    } else if ($case === 'fixedSum') {
        $out = $names;
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $out['total'] += $row['qty'];
            }
        }
    } else {
        return -1;
    }
    $sum = 0;
    $weight = 1;
    foreach ($out as $value) {
        $sum += $weight * $value;
        ++$weight;
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'groupPost', 'groupPre', 'groupDec', 'groupAdd', 'groupStep', 'groupSum', 'groupSub', 'slotPost',
        'slotPre', 'slotDec', 'slotAdd', 'slotStep', 'slotSum', 'slotSub', 'digitPost', 'digitPre',
        'digitDec', 'digitAdd', 'digitStep', 'digitSum', 'digitSub', 'nestedPost', 'nestedPre', 'nestedDec',
        'nestedAdd', 'nestedStep', 'nestedSum', 'nestedSub', 'optionalPost', 'optionalPre', 'optionalDec', 'optionalAdd',
        'optionalStep', 'optionalSum', 'optionalSub', 'localPost', 'localAdd', 'localStep', 'localSum', 'fixedSum',
    ];
    foreach ($cases as $case) {
        groupTotals($case, 500);
        $start = hrtime(true);
        $checksum = groupTotals($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
