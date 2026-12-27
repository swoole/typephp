<?php
declare(strict_types=1);

function extractNames(string $case, int $n): int
{
    $rows = [];
    $labels = [
        'user:id:0', 'user:id', 'admin:0', '0', '', ':', 'admin:guest', 'user:',
        'perm::read', 'user:42', 'a:b:c:d', '0:0', ':id', 'guest', 'perm::write', 'user::read',
    ];
    for ($i = 0; $i < 64; ++$i) {
        $name = $labels[($i * 7) % 16];
        $rows[] = [
            'id' => $i, 'code' => 'item_' . $i, 'name' => $name,
            'meta' => ['name' => $name], 'alias' => $i % 5 ? $name : null,
        ];
    }
    $sum = 0;
    $out = [];
    if ($case === 'listFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['name'])[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'listHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['name'], 2)[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'listNext') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['name'])[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'listTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'listThird') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['name'])[2] ?? '0';
            }
            $sum += count($out);
        }
    } else if ($case === 'listLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['name'], 3)[2] ?? 'none';
            }
            $sum += count($out);
        }
    } else if ($case === 'listMulti') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode('::', $row['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'listDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['name'], -1)[0] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode(':', $row['name'])[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode(':', $row['name'], 2)[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'indexNext') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode(':', $row['name'])[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode(':', $row['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexThird') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode(':', $row['name'])[2] ?? '0';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode(':', $row['name'], 3)[2] ?? 'none';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexMulti') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode('::', $row['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'indexDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['id']] = explode(':', $row['name'], -1)[0] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'codeFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode(':', $row['name'])[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode(':', $row['name'], 2)[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'codeNext') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode(':', $row['name'])[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'codeTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode(':', $row['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'codeThird') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode(':', $row['name'])[2] ?? '0';
            }
            $sum += count($out);
        }
    } else if ($case === 'codeLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode(':', $row['name'], 3)[2] ?? 'none';
            }
            $sum += count($out);
        }
    } else if ($case === 'codeMulti') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode('::', $row['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'codeDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[$row['code']] = explode(':', $row['name'], -1)[0] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['meta']['name'])[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['meta']['name'], 2)[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedNext') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['meta']['name'])[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['meta']['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedThird') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['meta']['name'])[2] ?? '0';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['meta']['name'], 3)[2] ?? 'none';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedMulti') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode('::', $row['meta']['name'], 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'nestedDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['meta']['name'], -1)[0] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['alias'] ?? '')[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['alias'] ?? '', 2)[0];
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalNext') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['alias'] ?? '')[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['alias'] ?? '', 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalThird') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['alias'] ?? '')[2] ?? '0';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['alias'] ?? '', 3)[2] ?? 'none';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalMulti') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode('::', $row['alias'] ?? '', 2)[1] ?? '';
            }
            $sum += count($out);
        }
    } else if ($case === 'optionalDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = explode(':', $row['alias'] ?? '', -1)[0] ?? '';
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
        'listFirst', 'listHead', 'listNext', 'listTail', 'listThird', 'listLast', 'listMulti', 'listDrop',
        'indexFirst', 'indexHead', 'indexNext', 'indexTail', 'indexThird', 'indexLast', 'indexMulti', 'indexDrop',
        'codeFirst', 'codeHead', 'codeNext', 'codeTail', 'codeThird', 'codeLast', 'codeMulti', 'codeDrop',
        'nestedFirst', 'nestedHead', 'nestedNext', 'nestedTail', 'nestedThird', 'nestedLast', 'nestedMulti', 'nestedDrop',
        'optionalFirst', 'optionalHead', 'optionalNext', 'optionalTail', 'optionalThird', 'optionalLast', 'optionalMulti', 'optionalDrop',
    ];
    foreach ($cases as $case) {
        extractNames($case, 500);
        $start = hrtime(true);
        $checksum = extractNames($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
