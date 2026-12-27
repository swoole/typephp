<?php
declare(strict_types=1);

function sumFields(string $case, int $n): int
{
    $rows = [];
    $notes = ['Admin', null, '  Admin ', 'User', ' staff ', '0', '', 'guest', 'User', 'admin-1', '  ', 'staff-2'];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = $i % 7 === 0 ? ['id' => $i] : ['id' => $i, 'note' => $notes[$i % 12]];
    }
    $sum = 0;
    if ($case === 'length') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row['note'] ?? '');
            }
        }
    } elseif ($case === 'trim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row['note'] ?? ''));
            }
        }
    } elseif ($case === 'left') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(ltrim($row['note'] ?? ''));
            }
        }
    } elseif ($case === 'right') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(rtrim($row['note'] ?? ''));
            }
        }
    } elseif ($case === 'mask') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row['note'] ?? '', ' '));
            }
        }
    } elseif ($case === 'blank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(trim($row['note'] ?? '') === '');
            }
        }
    } elseif ($case === 'filled') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(trim($row['note'] ?? '') !== '');
            }
        }
    } elseif ($case === 'clean') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(trim($row['note'] ?? '') === 'Admin');
            }
        }
    } elseif ($case === 'lower') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtolower($row['note'] ?? ''));
            }
        }
    } elseif ($case === 'upper') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtoupper($row['note'] ?? ''));
            }
        }
    } elseif ($case === 'role') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strtolower($row['note'] ?? '') === 'admin');
            }
        }
    } elseif ($case === 'code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strtoupper($row['note'] ?? '') === 'USER');
            }
        }
    } elseif ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with($row['note'] ?? '', 'Ad');
            }
        }
    } elseif ($case === 'suffix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_ends_with($row['note'] ?? '', 'er');
            }
        }
    } elseif ($case === 'contains') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains($row['note'] ?? '', 'mi');
            }
        }
    } elseif ($case === 'find') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strpos($row['note'] ?? '', 'mi') !== false);
            }
        }
    } elseif ($case === 'slice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr($row['note'] ?? '', 0, 3));
            }
        }
    } elseif ($case === 'tail') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr($row['note'] ?? '', -4));
            }
        }
    } elseif ($case === 'cut') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr($row['note'] ?? '', 2));
            }
        }
    } elseif ($case === 'ext') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(substr($row['note'] ?? '', -4) === 'dmin');
            }
        }
    } elseif ($case === 'head') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(substr($row['note'] ?? '', 0, 3) === 'Adm');
            }
        }
    } elseif ($case === 'middle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(substr($row['note'] ?? '', 3, 1) === 'i');
            }
        }
    } elseif ($case === 'last') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(substr($row['note'] ?? '', -1) !== '/');
            }
        }
    } elseif ($case === 'compare') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcasecmp($row['note'] ?? '', 'admin') === 0);
            }
        }
    } elseif ($case === 'numeric') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)is_numeric($row['note'] ?? '');
            }
        }
    } elseif ($case === 'pos') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strpos($row['note'] ?? '', 'Ad') === 0);
            }
        }
    } elseif ($case === 'int') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)($row['note'] ?? '');
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row['note'] ?? 'none');
            }
        }
    } elseif ($case === 'defaulted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row['note'] ?? 'none'));
            }
        }
    } elseif ($case === 'test') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with($row['note'] ?? 'none', 'n');
            }
        }
    } elseif ($case === 'search') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(stripos($row['note'] ?? '', 'ad') !== false);
            }
        }
    } elseif ($case === 'match') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strtolower($row['note'] ?? 'none') === 'none');
            }
        }
    } elseif ($case === 'equal') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcmp($row['note'] ?? '', 'Admin') === 0);
            }
        }
    } elseif ($case === 'span') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strspn($row['note'] ?? '', 'abcde');
            }
        }
    } elseif ($case === 'skip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strcspn($row['note'] ?? '', '- ');
            }
        }
    } elseif ($case === 'any') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strpbrk($row['note'] ?? '', '- ') !== false);
            }
        }
    } elseif ($case === 'part') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strstr($row['note'] ?? '', 'mi') !== false);
            }
        }
    } elseif ($case === 'reverse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strrpos($row['note'] ?? '', '-') !== false);
            }
        }
    } elseif ($case === 'first') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strncmp($row['note'] ?? '', 'Ad', 2) === 0);
            }
        }
    } elseif ($case === 'nocase') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strncasecmp($row['note'] ?? '', 'ad', 2) === 0);
            }
        }
    } elseif ($case === 'count') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += substr_count($row['note'] ?? '', '-');
            }
        }
    } elseif ($case === 'split') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(explode('-', $row['note'] ?? ''));
            }
        }
    } elseif ($case === 'token') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(explode('-', $row['note'] ?? '')[0]);
            }
        }
    } elseif ($case === 'replace') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(str_replace('-', '', $row['note'] ?? ''));
            }
        }
    } elseif ($case === 'strip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(rtrim($row['note'] ?? '', '0..9-'));
            }
        }
    } elseif ($case === 'norm') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strtolower(trim($row['note'] ?? '')) === 'admin');
            }
        }
    } elseif ($case === 'nonempty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(trim($row['note'] ?? '  ') !== '');
            }
        }
    } elseif ($case === 'leading') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(ltrim($row['note'] ?? 'guest', ' a..z'));
            }
        }
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'length', 'trim', 'left', 'right', 'mask', 'blank', 'filled', 'clean',
        'lower', 'upper', 'role', 'code', 'prefix', 'suffix', 'contains', 'find',
        'slice', 'tail', 'cut', 'ext', 'head', 'middle', 'last', 'compare',
        'numeric', 'pos', 'int', 'fallback', 'defaulted', 'test', 'search', 'match',
        'equal', 'span', 'skip', 'any', 'part', 'reverse', 'first', 'nocase',
        'count', 'split', 'token', 'replace', 'strip', 'norm', 'nonempty', 'leading',
    ];
    foreach ($cases as $case) {
        sumFields($case, 500);
        $start = hrtime(true);
        $checksum = sumFields($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
