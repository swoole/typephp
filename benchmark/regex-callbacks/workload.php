<?php
declare(strict_types=1);

function regexCallbacks(string $case, int $n): int
{
    $rows = [];
    $texts = [];
    $names = ['Blue', 'red', 'green', 'X', 'hello', '42', '', "caf\xC3\xA9"];
    for ($i = 0; $i < 64; ++$i) {
        $text = $i === 63 ? 'final' : $names[$i % 8];
        $texts[] = $text;
        $row = [
            'id' => $i + 1,
            'code' => $i % 3 ? (string) ($i + 101) : 'A' . $i,
            'slug' => $text . '-' . $i,
            'meta' => ['path' => '/api/' . $text . '/' . $i],
        ];
        if ($i % 3) {
            $row['tag'] = $i % 5 ? $text : null;
            $row['meta']['label'] = $text;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($texts, fn(string $s) => preg_match('~^[a-z]+$~', $s));
            $sum += count($out);
        }
    } else if ($case === 'filterTextCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($texts, static function (string $s): bool { return preg_match('~^[a-z]+$~', $s) === 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($texts, fn(string $s) => preg_match('~^[0-9]+$~', $s));
            $sum += count($out);
        }
    } else if ($case === 'filterNumberCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($texts, static fn(string $s): bool => !preg_match('~^[0-9]+$~', $s));
            $sum += count($out);
        }
    } else if ($case === 'filterCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r) => preg_match('~^A~', $r['code']));
            $sum += count($out);
        }
    } else if ($case === 'filterCodeCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return preg_match('~^A~', $r['code']) !== 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterSlug') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r) => preg_match('~^red-~i', $r['slug']));
            $sum += count($out);
        }
    } else if ($case === 'filterSlugCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => (bool) preg_match('~^red-~i', $r['slug']));
            $sum += count($out);
        }
    } else if ($case === 'filterPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r) => preg_match('~/[a-z]+/~', $r['meta']['path']));
            $sum += count($out);
        }
    } else if ($case === 'filterPathCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return preg_match('~/[a-z]+/~', $r['meta']['path']) === 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r) => preg_match('~^g~', $r['tag'] ?? ''));
            $sum += count($out);
        }
    } else if ($case === 'filterTagCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => !preg_match('~^g~', $r['tag'] ?? ''));
            $sum += count($out);
        }
    } else if ($case === 'filterLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r) => preg_match('~^.{3,}$~u', $r['meta']['label'] ?? ''));
            $sum += count($out);
        }
    } else if ($case === 'filterLabelCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return preg_match('~^.{3,}$~u', $r['meta']['label'] ?? '') !== 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterUnicode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($texts, fn(string $s) => preg_match('~\\x{e9}$~u', $s));
            $sum += count($out);
        }
    } else if ($case === 'filterUnicodeCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($texts, static fn(string $s): bool => (bool) preg_match('~\\x{e9}$~u', $s));
            $sum += count($out);
        }
    } else if ($case === 'mapText') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(string $s) => preg_match('~^[a-z]+$~', $s), $texts);
            $sum += count($out);
        }
    } else if ($case === 'mapTextCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (string $s): bool { return preg_match('~^[a-z]+$~', $s) === 1; }, $texts);
            $sum += count($out);
        }
    } else if ($case === 'mapNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(string $s) => preg_match('~^[0-9]+$~', $s), $texts);
            $sum += count($out);
        }
    } else if ($case === 'mapNumberCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $s): bool => !preg_match('~^[0-9]+$~', $s), $texts);
            $sum += count($out);
        }
    } else if ($case === 'mapCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r) => preg_match('~^A~', $r['code']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCodeCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return preg_match('~^A~', $r['code']) !== 1; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSlug') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r) => preg_match('~^red-~i', $r['slug']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSlugCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => (bool) preg_match('~^red-~i', $r['slug']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r) => preg_match('~/[a-z]+/~', $r['meta']['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPathCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return preg_match('~/[a-z]+/~', $r['meta']['path']) === 1; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r) => preg_match('~^g~', $r['tag'] ?? ''), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTagCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => !preg_match('~^g~', $r['tag'] ?? ''), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r) => preg_match('~^.{3,}$~u', $r['meta']['label'] ?? ''), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLabelCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return preg_match('~^.{3,}$~u', $r['meta']['label'] ?? '') !== 1; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapUnicode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(string $s) => preg_match('~\\x{e9}$~u', $s), $texts);
            $sum += count($out);
        }
    } else if ($case === 'mapUnicodeCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $s): bool => (bool) preg_match('~\\x{e9}$~u', $s), $texts);
            $sum += count($out);
        }
    } else if ($case === 'anyEarly') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($texts, fn(string $s, int $k) => preg_match('~^B~', $s));
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($texts, static function (string $s, int $k) { return preg_match('~^final$~', $s); });
        }
    } else if ($case === 'allMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => !preg_match('~z~', $r['slug']));
        }
    } else if ($case === 'allPath') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k) => preg_match('~^/api/~', $r['meta']['path']));
        }
    } else if ($case === 'findFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k) => preg_match('~^A~', $r['code']))['id'] ?? 0);
        }
    } else if ($case === 'findLast') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static function (array $r, int $k) { return preg_match('~final~', $r['slug']); })['id'] ?? 0);
        }
    } else if ($case === 'keyText') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($texts, fn(string $s, int $k) => preg_match('~^other~', $s)) ?? -1);
        }
    } else if ($case === 'keyNested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k) => preg_match('~/final/~', $r['meta']['path'])) ?? -1);
        }
    } else {
        return -1;
    }
    return $sum + crc32(serialize($out));
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'filterText', 'filterTextCheck', 'filterNumber', 'filterNumberCheck', 'filterCode', 'filterCodeCheck', 'filterSlug', 'filterSlugCheck',
        'filterPath', 'filterPathCheck', 'filterTag', 'filterTagCheck', 'filterLabel', 'filterLabelCheck', 'filterUnicode', 'filterUnicodeCheck',
        'mapText', 'mapTextCheck', 'mapNumber', 'mapNumberCheck', 'mapCode', 'mapCodeCheck', 'mapSlug', 'mapSlugCheck',
        'mapPath', 'mapPathCheck', 'mapTag', 'mapTagCheck', 'mapLabel', 'mapLabelCheck', 'mapUnicode', 'mapUnicodeCheck',
        'anyEarly', 'anyLate', 'allMissing', 'allPath', 'findFirst', 'findLast', 'keyText', 'keyNested',
    ];
    foreach ($cases as $case) {
        regexCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = regexCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
