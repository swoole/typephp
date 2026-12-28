<?php
declare(strict_types=1);

function rowRegex(string $case, int $n): int
{
    $rows = [];
    $names = ['Blue', 'red', 'green', 'X', 'hello', '42', '', "caf\xC3\xA9"];
    for ($i = 0; $i < 64; ++$i) {
        $name = $names[$i % 8];
        $row = [
            'code' => $i % 3 ? (string) ($i + 101) : 'A' . $i,
            'slug' => $name . '-' . $i,
            'email' => $i % 4 ? $name . '@example.net' : 'unknown',
            'meta' => [
                'path' => $i % 3 ? '/api/' . $name . '/' . $i : '/home',
                'file' => $i % 2 ? $name . '.PNG' : $name,
            ],
        ];
        if ($i % 4) {
            $row['locale'] = $i % 5 ? 'en-US' : null;
            $row['meta']['label'] = $name;
        }
        if ($i % 3) {
            $row['note'] = $i % 2 ? 'tag #' . $name : 'no tag';
        }
        $rows[] = $row;
    }
    $sum = 0;
    if ($case === 'if_digits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^([0-9]+)$~', $r['code'])) { ++$sum; }
            }
        }
    } else if ($case === 'miss_digits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~^([0-9]+)$~', $r['code'])) { ++$sum; }
            }
        }
    } else if ($case === 'strict_digits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~^([0-9]+)$~', $r['code']) === 1);
            }
        }
    } else if ($case === 'match_digits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~^([0-9]+)$~', $r['code'], $matches);
            }
        }
    } else if ($case === 'extract_digits') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^([0-9]+)$~', $r['code'], $matches)) { $sum += strlen($matches[1]); }
            }
        }
    } else if ($case === 'if_slug') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'])) { ++$sum; }
            }
        }
    } else if ($case === 'miss_slug') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'])) { ++$sum; }
            }
        }
    } else if ($case === 'strict_slug') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug']) === 1);
            }
        }
    } else if ($case === 'match_slug') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'], $matches);
            }
        }
    } else if ($case === 'extract_slug') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'], $matches)) { $sum += strlen($matches[1]); }
            }
        }
    } else if ($case === 'if_domain') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~@([^@ ]+)$~', $r['email'])) { ++$sum; }
            }
        }
    } else if ($case === 'miss_domain') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~@([^@ ]+)$~', $r['email'])) { ++$sum; }
            }
        }
    } else if ($case === 'strict_domain') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~@([^@ ]+)$~', $r['email']) === 1);
            }
        }
    } else if ($case === 'match_domain') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~@([^@ ]+)$~', $r['email'], $matches);
            }
        }
    } else if ($case === 'extract_domain') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~@([^@ ]+)$~', $r['email'], $matches)) { $sum += strlen($matches[1]); }
            }
        }
    } else if ($case === 'if_route') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^/api/([a-z]+)/~', $r['meta']['path'])) { ++$sum; }
            }
        }
    } else if ($case === 'miss_route') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~^/api/([a-z]+)/~', $r['meta']['path'])) { ++$sum; }
            }
        }
    } else if ($case === 'strict_route') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~^/api/([a-z]+)/~', $r['meta']['path']) === 1);
            }
        }
    } else if ($case === 'match_route') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~^/api/([a-z]+)/~', $r['meta']['path'], $matches);
            }
        }
    } else if ($case === 'extract_route') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^/api/([a-z]+)/~', $r['meta']['path'], $matches)) { $sum += strlen($matches[1]); }
            }
        }
    } else if ($case === 'if_ext') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'])) { ++$sum; }
            }
        }
    } else if ($case === 'miss_ext') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'])) { ++$sum; }
            }
        }
    } else if ($case === 'strict_ext') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file']) === 1);
            }
        }
    } else if ($case === 'match_ext') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'], $matches);
            }
        }
    } else if ($case === 'extract_ext') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'], $matches)) { $sum += strlen($matches[1]); }
            }
        }
    } else if ($case === 'if_locale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '')) { ++$sum; }
            }
        }
    } else if ($case === 'miss_locale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '')) { ++$sum; }
            }
        }
    } else if ($case === 'strict_locale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '') === 1);
            }
        }
    } else if ($case === 'match_locale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '', $matches);
            }
        }
    } else if ($case === 'extract_locale') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '', $matches)) { $sum += strlen($matches[1]); }
            }
        }
    } else if ($case === 'if_tag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '')) { ++$sum; }
            }
        }
    } else if ($case === 'miss_tag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '')) { ++$sum; }
            }
        }
    } else if ($case === 'strict_tag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '') === 1);
            }
        }
    } else if ($case === 'match_tag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '', $matches);
            }
        }
    } else if ($case === 'extract_tag') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '', $matches)) { $sum += strlen($matches[1]); }
            }
        }
    } else if ($case === 'if_word') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '')) { ++$sum; }
            }
        }
    } else if ($case === 'miss_word') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (!preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '')) { ++$sum; }
            }
        }
    } else if ($case === 'strict_word') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += (int) (preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '') === 1);
            }
        }
    } else if ($case === 'match_word') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                $sum += preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '', $matches);
            }
        }
    } else if ($case === 'extract_word') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $r) {
                if (preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '', $matches)) { $sum += strlen($matches[1]); }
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
        'if_digits', 'miss_digits', 'strict_digits', 'match_digits', 'extract_digits', 'if_slug', 'miss_slug', 'strict_slug',
        'match_slug', 'extract_slug', 'if_domain', 'miss_domain', 'strict_domain', 'match_domain', 'extract_domain', 'if_route',
        'miss_route', 'strict_route', 'match_route', 'extract_route', 'if_ext', 'miss_ext', 'strict_ext', 'match_ext',
        'extract_ext', 'if_locale', 'miss_locale', 'strict_locale', 'match_locale', 'extract_locale', 'if_tag', 'miss_tag',
        'strict_tag', 'match_tag', 'extract_tag', 'if_word', 'miss_word', 'strict_word', 'match_word', 'extract_word',
    ];
    foreach ($cases as $case) {
        rowRegex($case, 128);
        $start = hrtime(true);
        $checksum = rowRegex($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
