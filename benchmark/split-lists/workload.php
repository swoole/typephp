<?php
declare(strict_types=1);

function parseLines(string $case, int $n): int
{
    $lines = [];
    $wide = [];
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $first = $i % 3 ? 'item_' . $i : 'red';
        $second = $i % 5 ? ' value_' . $i . ' ' : '';
        $text = $first . ':' . $second . ':tail:feed:' . $i;
        $lines[] = $text;
        $wide[] = $first . '::' . $second . '::tail::feed::' . $i;
        $rows[] = ['text' => $text, 'meta' => ['text' => $text], 'alias' => $i % 4 ? $text : null];
    }
    $sum = 0;
    if ($case === 'listPair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [$a, $b] = explode(':', $line);
                $sum += strlen($a) + strlen($b);
            }
        }
    } else if ($case === 'listRest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [$a, $b] = explode(':', $line, 2);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'listStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [$a] = explode(':', $line);
                $sum += strlen($a);
            }
        }
    } else if ($case === 'listMiddle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [, $b] = explode(':', $line);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'listThree') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [$a, $b, $c] = explode(':', $line, 3);
                $sum += strlen($a) + strlen($b) + strlen($c);
            }
        }
    } else if ($case === 'listSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [$a, , $c] = explode(':', $line);
                $sum += strlen($a) + strlen($c);
            }
        }
    } else if ($case === 'listTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [$a, $b] = explode(':', $line, -1);
                $sum += strlen(trim($b));
            }
        }
    } else if ($case === 'listMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($lines as $line) {
                [$a, $b] = explode(':', $line, 2);
                if ($a === 'red') { $sum += strlen($b); }
            }
        }
    } else if ($case === 'widePair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [$a, $b] = explode('::', $line);
                $sum += strlen($a) + strlen($b);
            }
        }
    } else if ($case === 'wideRest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [$a, $b] = explode('::', $line, 2);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'wideStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [$a] = explode('::', $line);
                $sum += strlen($a);
            }
        }
    } else if ($case === 'wideMiddle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [, $b] = explode('::', $line);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'wideThree') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [$a, $b, $c] = explode('::', $line, 3);
                $sum += strlen($a) + strlen($b) + strlen($c);
            }
        }
    } else if ($case === 'wideSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [$a, , $c] = explode('::', $line);
                $sum += strlen($a) + strlen($c);
            }
        }
    } else if ($case === 'wideTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [$a, $b] = explode('::', $line, -1);
                $sum += strlen(trim($b));
            }
        }
    } else if ($case === 'wideMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($wide as $line) {
                [$a, $b] = explode('::', $line, 2);
                if ($a === 'red') { $sum += strlen($b); }
            }
        }
    } else if ($case === 'fieldPair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['text']);
                $sum += strlen($a) + strlen($b);
            }
        }
    } else if ($case === 'fieldRest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['text'], 2);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'fieldStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a] = explode(':', $line['text']);
                $sum += strlen($a);
            }
        }
    } else if ($case === 'fieldMiddle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [, $b] = explode(':', $line['text']);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'fieldThree') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b, $c] = explode(':', $line['text'], 3);
                $sum += strlen($a) + strlen($b) + strlen($c);
            }
        }
    } else if ($case === 'fieldSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, , $c] = explode(':', $line['text']);
                $sum += strlen($a) + strlen($c);
            }
        }
    } else if ($case === 'fieldTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['text'], -1);
                $sum += strlen(trim($b));
            }
        }
    } else if ($case === 'fieldMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['text'], 2);
                if ($a === 'red') { $sum += strlen($b); }
            }
        }
    } else if ($case === 'nestedPair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['meta']['text']);
                $sum += strlen($a) + strlen($b);
            }
        }
    } else if ($case === 'nestedRest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['meta']['text'], 2);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'nestedStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a] = explode(':', $line['meta']['text']);
                $sum += strlen($a);
            }
        }
    } else if ($case === 'nestedMiddle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [, $b] = explode(':', $line['meta']['text']);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'nestedThree') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b, $c] = explode(':', $line['meta']['text'], 3);
                $sum += strlen($a) + strlen($b) + strlen($c);
            }
        }
    } else if ($case === 'nestedSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, , $c] = explode(':', $line['meta']['text']);
                $sum += strlen($a) + strlen($c);
            }
        }
    } else if ($case === 'nestedTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['meta']['text'], -1);
                $sum += strlen(trim($b));
            }
        }
    } else if ($case === 'nestedMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['meta']['text'], 2);
                if ($a === 'red') { $sum += strlen($b); }
            }
        }
    } else if ($case === 'defaultPair') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a');
                $sum += strlen($a) + strlen($b);
            }
        }
    } else if ($case === 'defaultRest') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a', 2);
                $sum += strlen($b);
            }
        }
    } else if ($case === 'defaultStart') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a] = explode(':', $line['alias'] ?? 'x:y:z:w:a');
                $sum += strlen($a);
            }
        }
    } else if ($case === 'defaultMiddle') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a');
                $sum += strlen($b);
            }
        }
    } else if ($case === 'defaultThree') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b, $c] = explode(':', $line['alias'] ?? 'x:y:z:w:a', 3);
                $sum += strlen($a) + strlen($b) + strlen($c);
            }
        }
    } else if ($case === 'defaultSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, , $c] = explode(':', $line['alias'] ?? 'x:y:z:w:a');
                $sum += strlen($a) + strlen($c);
            }
        }
    } else if ($case === 'defaultTrim') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a', -1);
                $sum += strlen(trim($b));
            }
        }
    } else if ($case === 'defaultMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $line) {
                [$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a', 2);
                if ($a === 'red') { $sum += strlen($b); }
            }
        }
    } else {
        return -1;
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'listPair', 'listRest', 'listStart', 'listMiddle', 'listThree', 'listSkip', 'listTrim', 'listMatch',
        'widePair', 'wideRest', 'wideStart', 'wideMiddle', 'wideThree', 'wideSkip', 'wideTrim', 'wideMatch',
        'fieldPair', 'fieldRest', 'fieldStart', 'fieldMiddle', 'fieldThree', 'fieldSkip', 'fieldTrim', 'fieldMatch',
        'nestedPair', 'nestedRest', 'nestedStart', 'nestedMiddle', 'nestedThree', 'nestedSkip', 'nestedTrim', 'nestedMatch',
        'defaultPair', 'defaultRest', 'defaultStart', 'defaultMiddle', 'defaultThree', 'defaultSkip', 'defaultTrim', 'defaultMatch',
    ];
    foreach ($cases as $case) {
        parseLines($case, 500);
        $start = hrtime(true);
        $checksum = parseLines($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
