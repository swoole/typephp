<?php
declare(strict_types=1);

function sumFields(string $case, int $n): int
{
    $rows = [];
    $names = ['ID-123.csv', '  id-123.CSV ', '123', 'ID-99.txt', '  ', 'records-12.csv', '2026', 'data-set-8.txt'];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = ['id' => $i, 'name' => $names[$i % 8]];
    }
    $offset = 2;
    $sum = 0;
    if ($case === 'first') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)($row['name'][0] === 'I');
            }
        }
    } elseif ($case === 'end') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)($row['name'][-1] === 'v');
            }
        }
    } elseif ($case === 'byte') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ord($row['name'][0]);
            }
        }
    } elseif ($case === 'compare') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcmp($row['name'], '123') === 0);
            }
        }
    } elseif ($case === 'nocase') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcasecmp($row['name'], 'ID-123.csv') === 0);
            }
        }
    } elseif ($case === 'parts') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(explode('-', $row['name']));
            }
        }
    } elseif ($case === 'lastbyte') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ord($row['name'][-1]);
            }
        }
    } elseif ($case === 'pair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ord($row['name'][0]) + ord($row['name'][1]);
            }
        }
    } elseif ($case === 'has') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)isset($row['name'][3]);
            }
        }
    } elseif ($case === 'tail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)isset($row['name'][-1]);
            }
        }
    } elseif ($case === 'empty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)empty($row['name'][4]);
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row['name'][5] ?? '');
            }
        }
    } elseif ($case === 'code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(($row['name'][6] ?? '') === '.');
            }
        }
    } elseif ($case === 'head') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(explode('-', $row['name'])[0]);
            }
        }
    } elseif ($case === 'split') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(explode('-', $row['name'], 2));
            }
        }
    } elseif ($case === 'column') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(explode('-', $row['name'], 2)[1] ?? '');
            }
        }
    } elseif ($case === 'span') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strspn($row['name'], '0123456789');
            }
        }
    } elseif ($case === 'skip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strcspn($row['name'], '-.');
            }
        }
    } elseif ($case === 'prefix2') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strncmp($row['name'], 'ID', 2) === 0);
            }
        }
    } elseif ($case === 'find') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strpbrk($row['name'], '-.') !== false);
            }
        }
    } elseif ($case === 'index') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)isset($row['name'][$offset]);
            }
        }
    } elseif ($case === 'blank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)empty($row['name'][-1]);
            }
        }
    } elseif ($case === 'defaulted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row['name'][6] ?? 'na');
            }
        }
    } elseif ($case === 'present') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(($row['name'][5] ?? '') !== '');
            }
        }
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'first', 'end', 'byte', 'compare', 'nocase', 'parts', 'lastbyte', 'pair',
        'has', 'tail', 'empty', 'fallback', 'code', 'head', 'split', 'column',
        'span', 'skip', 'prefix2', 'find', 'index', 'blank', 'defaulted', 'present',
    ];
    foreach ($cases as $case) {
        sumFields($case, 500);
        $start = hrtime(true);
        $checksum = sumFields($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
