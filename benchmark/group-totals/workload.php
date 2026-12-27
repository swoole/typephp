<?php
declare(strict_types=1);

function newTotals(string $case, int $n): int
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
    $sum = 0;
    $out = [];
    if ($case === 'groupCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] = ($out[$row['group']] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'groupStep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] = ($out[$row['group']] ?? 0) - $step;
            }
            $sum += count($out);
        }
    } else if ($case === 'groupRev') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] = 1 + ($out[$row['group']] ?? 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'groupSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] = ($out[$row['group']] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'groupSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] = ($out[$row['group']] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'groupInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] ??= 0;
                $out[$row['group']]++;
            }
            $sum += count($out);
        }
    } else if ($case === 'groupDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['group']] ??= 0;
                $out[$row['group']] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ($out[$row['id']] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'slotStep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ($out[$row['id']] ?? 0) - $step;
            }
            $sum += count($out);
        }
    } else if ($case === 'slotRev') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = 1 + ($out[$row['id']] ?? 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'slotSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ($out[$row['id']] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = ($out[$row['id']] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'slotInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] ??= 0;
                $out[$row['id']]++;
            }
            $sum += count($out);
        }
    } else if ($case === 'slotDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] ??= 0;
                $out[$row['id']] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] = ($out[$row['digit']] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'digitStep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] = ($out[$row['digit']] ?? 0) - $step;
            }
            $sum += count($out);
        }
    } else if ($case === 'digitRev') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] = 1 + ($out[$row['digit']] ?? 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'digitSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] = ($out[$row['digit']] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] = ($out[$row['digit']] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'digitInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] ??= 0;
                $out[$row['digit']]++;
            }
            $sum += count($out);
        }
    } else if ($case === 'digitDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['digit']] ??= 0;
                $out[$row['digit']] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedStep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) - $step;
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedRev') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] = 1 + ($out[$row['meta']['group']] ?? 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] ??= 0;
                $out[$row['meta']['group']]++;
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['meta']['group']] ??= 0;
                $out[$row['meta']['group']] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalStep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) - $step;
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalRev') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] = 1 + ($out[$row['tag'] ?? 'other'] ?? 0);
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalSub') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) - $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] ??= 0;
                $out[$row['tag'] ?? 'other']++;
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['tag'] ?? 'other'] ??= 0;
                $out[$row['tag'] ?? 'other'] += $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'localCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] = ($out[$key] ?? 0) + 1;
            }
            $sum += count($out);
        }
    } else if ($case === 'localStep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] = ($out[$key] ?? 0) - $step;
            }
            $sum += count($out);
        }
    } else if ($case === 'localSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] = ($out[$key] ?? 0) + $row['qty'];
            }
            $sum += count($out);
        }
    } else if ($case === 'localInit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] ??= 0;
                $out[$key]++;
            }
            $sum += count($out);
        }
    } else if ($case === 'localDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $key = $row['group'];
                $out[$key] ??= 0;
                $out[$key] += $row['qty'];
            }
            $sum += count($out);
        }
    } else {
        return -1;
    }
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
        'groupCount', 'groupStep', 'groupRev', 'groupSum', 'groupSub', 'groupInit', 'groupDefault', 'slotCount',
        'slotStep', 'slotRev', 'slotSum', 'slotSub', 'slotInit', 'slotDefault', 'digitCount', 'digitStep',
        'digitRev', 'digitSum', 'digitSub', 'digitInit', 'digitDefault', 'nestedCount', 'nestedStep', 'nestedRev',
        'nestedSum', 'nestedSub', 'nestedInit', 'nestedDefault', 'optionalCount', 'optionalStep', 'optionalRev', 'optionalSum',
        'optionalSub', 'optionalInit', 'optionalDefault', 'localCount', 'localStep', 'localSum', 'localInit', 'localDefault',
    ];
    foreach ($cases as $case) {
        newTotals($case, 500);
        $start = hrtime(true);
        $checksum = newTotals($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
