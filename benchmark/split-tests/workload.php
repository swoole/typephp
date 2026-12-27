<?php
declare(strict_types=1);

function countParts(string $case, int $n): int
{
    $values = [];
    $rows = [];
    $samples = [
        'user:id:0', 'user:id', 'admin:0', '0', '', ':', 'admin:guest', 'user:',
        'perm::read', 'user:42', 'a:b:c:d', '0:0', ':id', 'guest', 'perm::write', 'user::read',
    ];
    for ($i = 0; $i < 64; ++$i) {
        $text = $samples[($i * 7) % 16];
        $values[] = $text;
        $row = ['text' => $text, 'meta' => ['text' => $text]];
        if ($i % 7) {
            $row['note'] = $i % 5 ? $text : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    if ($case === 'vFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (explode(':', $value)[0] === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (explode(':', $value, 2)[0] !== 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vBlank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (explode(':', $value)[0] === '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vPair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((explode(':', $value)[1] ?? '') === 'id') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vRest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((explode(':', $value, 2)[1] ?? '') !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vLast') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((explode(':', $value)[2] ?? '0') === '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((explode(':', $value)[1] ?? null) === null) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vZero') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((explode(':', $value, 2)[1] ?? null) === '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vDefault') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ('guest' === (explode(':', $value, 2)[1] ?? 'guest')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vMulti') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((explode('::', $value, 2)[1] ?? '') === 'read') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vBefore') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (explode('::', $value, 2)[0] === 'perm') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vIndex') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset(explode(':', $value)[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vThird') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset(explode(':', $value)[2])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vLimited') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (isset(explode(':', $value, 2)[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (empty(explode(':', $value)[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vSet') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (!empty(explode(':', $value, 2)[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if (!empty(explode(':', $value)[0])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'vNegative') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($values as $value) {
                if ((explode(':', $value, -1)[0] ?? '') === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (explode(':', $row['text'])[0] === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (explode(':', $row['text'], 2)[0] !== 'admin') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rBlank') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (explode(':', $row['text'])[0] === '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rPair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode(':', $row['text'])[1] ?? '') === 'id') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rRest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode(':', $row['text'], 2)[1] ?? '') !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rLast') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode(':', $row['text'])[2] ?? '0') === '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode(':', $row['text'])[1] ?? null) === null) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rZero') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode(':', $row['text'], 2)[1] ?? null) === '0') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rDefault') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ('guest' === (explode(':', $row['text'], 2)[1] ?? 'guest')) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rMulti') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode('::', $row['text'], 2)[1] ?? '') === 'read') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rBefore') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (explode('::', $row['text'], 2)[0] === 'perm') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rIndex') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset(explode(':', $row['text'])[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rThird') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset(explode(':', $row['text'])[2])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rLimited') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset(explode(':', $row['text'], 2)[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (empty(explode(':', $row['text'])[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rSet') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!empty(explode(':', $row['text'], 2)[1])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (!empty(explode(':', $row['text'])[0])) {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'rNegative') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode(':', $row['text'], -1)[0] ?? '') === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (explode(':', $row['note'] ?? '', 2)[0] === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'fallback') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if ((explode(':', $row['note'] ?? '', 2)[1] ?? '') !== '') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (explode(':', $row['meta']['text'])[0] === 'user') {
                    ++$sum;
                }
            }
        }
    } elseif ($case === 'deep') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (isset(explode(':', $row['meta']['text'])[1])) {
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
        'vFirst', 'vPrefix', 'vBlank', 'vPair', 'vRest', 'vLast', 'vMissing', 'vZero',
        'vDefault', 'vMulti', 'vBefore', 'vIndex', 'vThird', 'vLimited', 'vEmpty', 'vSet',
        'vKey', 'vNegative', 'rFirst', 'rPrefix', 'rBlank', 'rPair', 'rRest', 'rLast',
        'rMissing', 'rZero', 'rDefault', 'rMulti', 'rBefore', 'rIndex', 'rThird', 'rLimited',
        'rEmpty', 'rSet', 'rKey', 'rNegative', 'optional', 'fallback', 'nested', 'deep',
    ];
    foreach ($cases as $case) {
        countParts($case, 500);
        $start = hrtime(true);
        $checksum = countParts($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
