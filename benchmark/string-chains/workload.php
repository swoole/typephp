<?php
declare(strict_types=1);

function sumNormalized(string $case, int $n): int
{
    $rows = [];
    $names = [
        '  Admin ', 'USER', 'id-42.txt', ' Guest', 'user-id', '  ', 'a', 'Admin',
        ' log-12.TXT ', 'staff-9', '0', ' USER ', 'ID-5', 'admin-1', 'data-ID.txt', '',
    ];
    for ($i = 0; $i < 64; ++$i) {
        $row = ['name' => $names[$i % 16]];
        if ($i % 7 !== 0) {
            $row['note'] = $i % 5 ? $names[($i * 3) % 16] : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    if ($case === 'trim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row['name']));
            }
        }
    } elseif ($case === 'lower') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtolower($row['name']));
            }
        }
    } elseif ($case === 'upper') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtoupper($row['name']));
            }
        }
    } elseif ($case === 'lowerTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtolower(trim($row['name'])));
            }
        }
    } elseif ($case === 'upperTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtoupper(trim($row['name'])));
            }
        }
    } elseif ($case === 'trimLower') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim(strtolower($row['name'])));
            }
        }
    } elseif ($case === 'trimUpper') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim(strtoupper($row['name'])));
            }
        }
    } elseif ($case === 'left') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtolower(ltrim($row['name'])));
            }
        }
    } elseif ($case === 'right') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtoupper(rtrim($row['name'])));
            }
        }
    } elseif ($case === 'both') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(ltrim(rtrim($row['name'])));
            }
        }
    } elseif ($case === 'ucfirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(ucfirst($row['name']));
            }
        }
    } elseif ($case === 'lcfirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(lcfirst($row['name']));
            }
        }
    } elseif ($case === 'title') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(ucfirst(strtolower(trim($row['name']))));
            }
        }
    } elseif ($case === 'firstTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim(ucfirst($row['name'])));
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtolower(trim($row['note'] ?? '')));
            }
        }
    } elseif ($case === 'slice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr($row['name'], 1, 5));
            }
        }
    } elseif ($case === 'sliceLower') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(strtolower(substr($row['name'], 1, 5)));
            }
        }
    } elseif ($case === 'trimSlice') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim(substr($row['name'], 1, 5)));
            }
        }
    } elseif ($case === 'sliceTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr(trim($row['name']), 0, 5));
            }
        }
    } elseif ($case === 'suffix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr(strtolower(trim($row['name'])), -3));
            }
        }
    } elseif ($case === 'clean') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(substr(trim($row['name']), 1, -1));
            }
        }
    } elseif ($case === 'start') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with(trim($row['name']), 'Admin');
            }
        }
    } elseif ($case === 'end') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_ends_with(trim($row['name']), '.txt');
            }
        }
    } elseif ($case === 'has') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains(trim($row['name']), 'dm');
            }
        }
    } elseif ($case === 'lowerStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with(strtolower($row['name']), 'admin');
            }
        }
    } elseif ($case === 'upperEnd') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_ends_with(strtoupper($row['name']), 'TXT');
            }
        }
    } elseif ($case === 'lowerHas') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains(strtolower($row['name']), 'id');
            }
        }
    } elseif ($case === 'normStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with(strtolower(trim($row['name'])), 'admin');
            }
        }
    } elseif ($case === 'normEnd') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_ends_with(strtoupper(trim($row['name'])), 'TXT');
            }
        }
    } elseif ($case === 'normHas') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains(strtolower(trim($row['name'])), 'user');
            }
        }
    } elseif ($case === 'search') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strpos(trim($row['name']), 'id') !== false);
            }
        }
    } elseif ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strpos(strtolower(trim($row['name'])), 'user') === 0);
            }
        }
    } elseif ($case === 'optionalHas') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains(strtolower(trim($row['note'] ?? '')), 'id');
            }
        }
    } elseif ($case === 'optionalEnd') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_ends_with(trim($row['note'] ?? ''), '.txt');
            }
        }
    } elseif ($case === 'piece') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains(substr($row['name'], 1, 5), 'd');
            }
        }
    } elseif ($case === 'clip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with(substr($row['name'], 1), 'A');
            }
        }
    } elseif ($case === 'compare') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcasecmp(trim($row['name']), 'admin') === 0);
            }
        }
    } elseif ($case === 'compareCase') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcmp(strtolower(trim($row['name'])), 'admin') === 0);
            }
        }
    } elseif ($case === 'split') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(explode('-', trim($row['name'])));
            }
        }
    } elseif ($case === 'count') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += substr_count(trim($row['name']), '-');
            }
        }
    } elseif ($case === 'blank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (trim($row['name']) === '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'admin') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strtolower(trim($row['name'])) === 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'user') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strtoupper(trim($row['name'])) !== 'USER') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'notEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strtolower(trim($row['name'])) !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optionalEq') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strtolower(trim($row['note'] ?? '')) === 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'ext') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (strtolower(substr($row['name'], -4)) === '.txt') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'role') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (substr(strtolower(trim($row['name'])), 0, 4) === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'category') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (trim(strtolower($row['name'])) === 'guest') {
                    ++$sum;
                }
            }
        }
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'trim', 'lower', 'upper', 'lowerTrim', 'upperTrim', 'trimLower', 'trimUpper', 'left',
        'right', 'both', 'ucfirst', 'lcfirst', 'title', 'firstTrim', 'optional', 'slice',
        'sliceLower', 'trimSlice', 'sliceTrim', 'suffix', 'clean', 'start', 'end', 'has',
        'lowerStart', 'upperEnd', 'lowerHas', 'normStart', 'normEnd', 'normHas', 'search', 'prefix',
        'optionalHas', 'optionalEnd', 'piece', 'clip', 'compare', 'compareCase', 'split', 'count',
        'blank', 'admin', 'user', 'notEmpty', 'optionalEq', 'ext', 'role', 'category',
    ];
    foreach ($cases as $case) {
        sumNormalized($case, 500);
        $start = hrtime(true);
        $checksum = sumNormalized($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
