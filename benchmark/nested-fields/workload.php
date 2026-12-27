<?php
declare(strict_types=1);

function sumNested(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $stats = [
            'qty' => ($i * 13) % 29 + 1, 'cost' => $i % 7 + 1, 'price' => ($i + 1) / 8.0,
            'flags' => ($i * 7919) & 65535, 'extra' => $i % 3 ? $i : null,
            'values' => [$i % 7, $i % 5 + 1, $i % 4 + 2],
            'map' => $i % 2 ? ['a' => null, 'b' => 1] : ['b' => 2],
        ];
        $profile = [
            'name' => ($i % 3 ? 'item-' : 'log-') . $i,
            'nick' => $i % 4 ? ' ab' . $i . ' ' : null, 'status' => $i % 2 ? 'ok' : 'off',
        ];
        $rows[] = ['stats' => $stats, 'profile' => $profile, 'meta' => ['stats' => $stats]];
    }
    $sum = 0;
    if ($case === 'quantity') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stats']['qty'];
            }
        }
    } elseif ($case === 'increment') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stats']['qty'] + 1;
            }
        }
    } elseif ($case === 'cost') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stats']['qty'] * $row['stats']['cost'];
            }
        }
    } elseif ($case === 'weighted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stats']['qty'] * $row['stats']['cost'] + 1;
            }
        }
    } elseif ($case === 'divide') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row['stats']['qty'], 4);
            }
        }
    } elseif ($case === 'pages') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += intdiv($row['stats']['qty'] + 9, 10);
            }
        }
    } elseif ($case === 'abs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += abs($row['stats']['qty'] - $row['stats']['cost']);
            }
        }
    } elseif ($case === 'min') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += min(10, $row['stats']['qty']);
            }
        }
    } elseif ($case === 'limit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max(0, $row['stats']['qty'] - 3);
            }
        }
    } elseif ($case === 'mask') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stats']['flags'] & 7;
            }
        }
    } elseif ($case === 'byte') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['stats']['flags'] >> 8) & 255;
            }
        }
    } elseif ($case === 'mod') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stats']['qty'] % 3;
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += $row['stats']['extra'] ?? 0;
            }
        }
    } elseif ($case === 'gift') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += ($row['stats']['extra'] ?? 0) * 2;
            }
        }
    } elseif ($case === 'bit') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(($row['stats']['flags'] & 8) !== 0);
            }
        }
    } elseif ($case === 'amount') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)round($row['stats']['price'] * $row['stats']['qty'], 2);
            }
        }
    } elseif ($case === 'count') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count($row['stats']['values']);
            }
        }
    } elseif ($case === 'values') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_values($row['stats']['values']));
            }
        }
    } elseif ($case === 'keys') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(array_keys($row['stats']['values']));
            }
        }
    } elseif ($case === 'sum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_sum($row['stats']['values']);
            }
        }
    } elseif ($case === 'product') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_product($row['stats']['values']);
            }
        }
    } elseif ($case === 'maximum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += max($row['stats']['values']);
            }
        }
    } elseif ($case === 'minimum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += min($row['stats']['values']);
            }
        }
    } elseif ($case === 'member') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)in_array(3, $row['stats']['values'], true);
            }
        }
    } elseif ($case === 'found') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(array_search(3, $row['stats']['values'], true) !== false);
            }
        }
    } elseif ($case === 'key') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)array_key_exists('a', $row['stats']['map']);
            }
        }
    } elseif ($case === 'first') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_key_first($row['stats']['values']);
            }
        }
    } elseif ($case === 'last') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_key_last($row['stats']['values']);
            }
        }
    } elseif ($case === 'length') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen($row['profile']['name']);
            }
        }
    } elseif ($case === 'equal') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)(strcmp($row['profile']['name'], 'item-1') === 0);
            }
        }
    } elseif ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_starts_with($row['profile']['name'], 'item');
            }
        }
    } elseif ($case === 'seek') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strcspn($row['profile']['name'], '-');
            }
        }
    } elseif ($case === 'split') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count(explode('-', $row['profile']['name']));
            }
        }
    } elseif ($case === 'token') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(explode('-', $row['profile']['name'])[0]);
            }
        }
    } elseif ($case === 'replace') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(str_replace('-', '', $row['profile']['name']));
            }
        }
    } elseif ($case === 'trim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row['profile']['name'], '0..9'));
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += strlen(trim($row['profile']['nick'] ?? ''));
            }
        }
    } elseif ($case === 'code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += (int)str_contains($row['profile']['nick'] ?? '', 'ab');
            }
        }
    } elseif ($case === 'meta') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += count($row['meta']['stats']['values']);
            }
        }
    } elseif ($case === 'deep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                $sum += array_sum($row['meta']['stats']['values']);
            }
        }
    } elseif ($case === 'positive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['stats']['qty'] > 5) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'active') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['stats']['flags'] & 1) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'range') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['stats']['flags'] >> 8) > 127) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'checked') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (($row['stats']['extra'] ?? 0) > 1) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'stock') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['stats']['qty'] >= $row['stats']['cost']) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'match') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['meta']['stats']['qty'] % 2 === 0) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'has') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset($row['profile']['nick'])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'status') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ($row['profile']['status'] === 'ok') {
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
        'quantity', 'increment', 'cost', 'weighted', 'divide', 'pages', 'abs', 'min',
        'limit', 'mask', 'byte', 'mod', 'optional', 'gift', 'bit', 'amount',
        'count', 'values', 'keys', 'sum', 'product', 'maximum', 'minimum', 'member',
        'found', 'key', 'first', 'last', 'length', 'equal', 'prefix', 'seek',
        'split', 'token', 'replace', 'trim', 'fallback', 'code', 'meta', 'deep',
        'positive', 'active', 'range', 'checked', 'stock', 'match', 'has', 'status',
    ];
    foreach ($cases as $case) {
        sumNested($case, 500);
        $start = hrtime(true);
        $checksum = sumNested($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
