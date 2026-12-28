--TEST--
Merging arrays in callbacks preserves keys, overwrites, references, short circuits and diagnostics
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class MergeRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return [$key => 1, 8 => 2]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function verifyMerged(array $rows): void
{
    $joined = array_map(fn($r) => array_merge($r['a'], $r['b']), $rows);
    $patched = array_map(fn($r) => array_replace($r['a'], $r['b']), $rows);
    $spread = array_map(fn($r) => [...$r['a'], ...$r['b']], $rows);
    $sizes = array_map(fn($r) => [
        count(array_merge($r['a'], $r['b'])), count(array_replace($r['a'], $r['b'])),
        count([...$r['a'], ...$r['b']]),
    ], $rows);
    $values = array_map(fn($r) => [
        array_merge($r['a'], $r['b'])[0] ?? 'missing', [...$r['a'], ...$r['b']][2] ?? 'missing',
        array_replace($r['a'], $r['b'])[2] ?? 'missing', array_merge($r['a'], $r['b'])['x'] ?? 'missing',
        array_replace($r['a'], $r['b'])['02'] ?? 'missing', [...$r['a'], ...$r['b']]['x'] ?? 'missing',
    ], $rows);
    $merge = 'array_merge';
    $replace = 'array_replace';
    $bad = 0;
    foreach ($rows as $k => $row) {
        $m = $merge($row['a'], $row['b']);
        $p = $replace($row['a'], $row['b']);
        if ($joined[$k] !== $m || $patched[$k] !== $p || $spread[$k] !== $m
            || $sizes[$k] !== [count($m), count($p), count($m)]
            || $values[$k] !== [$m[0] ?? 'missing', $m[2] ?? 'missing', $p[2] ?? 'missing',
                $m['x'] ?? 'missing', $p['02'] ?? 'missing', $m['x'] ?? 'missing']) {
            ++$bad;
        }
    }
    $kept = array_filter($rows, fn($r) => isset(array_replace($r['a'], $r['b'])['x']));
    $key = array_find_key($rows, fn($r, $k) => $k !== 'skip' && isset([...$r['a'], ...$r['b']][2]));
    $sum = array_reduce($rows, fn($s, $r) => $s + count(array_merge($r['a'], $r['b'])), 0);
    echo json_encode([$bad, array_keys($kept), $key, $sum]), "\n";
}

function mergeRefs(mixed $n): void
{
    $rows = [['a' => [2 => &$n], 'b' => ['x' => &$n]]];
    $saved = array_map(fn($r) => [
        array_merge($r['a'], $r['b']), array_replace($r['a'], $r['b']), [...$r['a'], ...$r['b']],
        array_merge($r['a'], $r['b'])[0], array_replace($r['a'], $r['b'])['x'],
    ], $rows);
    $n = 9;
    echo json_encode($saved), "\n";
}

function main(): void
{
    $hole = [1, 2, 3, 4, 5];
    unset($hole[1], $hole[3]);
    $sets = [[], [8], $hole, ['x' => 3, 2 => 9, -7 => 2, '02' => 0], ['x' => null, '02' => 4],
        ["a\0b" => 1, '' => 8, 0 => 6, 2 => null], [1, 2, 3]];
    $rows = ['skip' => ['a' => $hole, 'b' => []]];
    foreach ($sets as $a) {
        foreach ($sets as $b) {
            $rows[] = ['a' => $a, 'b' => $b];
        }
    }
    verifyMerged([]);
    verifyMerged($rows);
    mergeRefs(7);
    $tail = [4, 2, 1];
    unset($tail[2]);
    $optional = [['a' => $tail], ['a' => null, 'b' => $tail], []];
    $outputs = array_map(fn($r) => [...($r['a'] ?? []), ...($r['b'] ?? [])], $optional);
    foreach ($outputs as $part) {
        $part[] = 5;
        echo json_encode($part), "\n";
    }
    $good = ['a' => [1], 'b' => [2]];
    $iters = [$good, ['a' => new ArrayIterator(['x' => 5, 7 => 0]), 'b' => ['x' => 4, 4 => 1]]];
    echo json_encode(array_map(fn($r) => [...$r['a'], ...$r['b']], $iters)), "\n";
    $objects = [$good, new MergeRow()];
    echo json_encode(array_map(fn($r) => array_merge($r['a'], $r['b']), $objects)), "\n";
    echo json_encode(array_any($objects, fn($r, $k) => $k === 0 && isset(array_merge($r['a'], $r['b'])[1]))), "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [$good, ['a' => []]];
    try {
        array_map(fn($r) => array_merge($r['a'], $r['b']), $missing);
    } catch (TypeError $e) {
        echo "missing merge\n";
    }
    try {
        array_map(fn($r) => array_replace($r['a'], $r['b']), $missing);
    } catch (TypeError $e) {
        echo "missing replace\n";
    }
    try {
        array_map(fn($r) => [...$r['a'], ...$r['b']], $missing);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    $short = [$good, ['a' => [], 'b' => ['name' => 'ok']]];
    echo json_encode(array_map(fn($r) => array_merge($r['a'], $r['b'])[0], $short)), "\n";
    echo json_encode(array_map(fn($r) => array_replace($r['a'], $r['b'])['name'], $short)), "\n";
    echo json_encode(array_map(fn($r) => [...$r['a'], ...$r['b']][1], $short)), "\n";
    restore_error_handler();
}
?>
--EXPECT--
[0,[],null,0]
[0,[3,10,17,21,22,23,24,26,27,31,38,45],2,231]
[[{"0":9,"x":9},{"2":9,"x":9},{"0":9,"x":9},7,7]]
[4,2,5]
[4,2,5]
[5]
[[1,2],{"x":4,"0":0,"1":1}]
get a
get b
[[1,2],{"a":1,"0":2,"b":1,"1":2}]
true
2 Undefined array key "b"
missing merge
2 Undefined array key "b"
missing replace
2 Undefined array key "b"
Only arrays and Traversables can be unpacked, null given
2 Undefined array key 0
[1,null]
2 Undefined array key "name"
[null,"ok"]
2 Undefined array key 1
[2,null]
