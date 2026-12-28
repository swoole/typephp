--TEST--
Array key intersection and difference in callbacks preserve keys, null masks, references and diagnostics
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class KeySetRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return [$key => 7, 5 => null]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function keySets(array $rows, array $mask): void
{
    $pairs = array_map(fn($r) => [
        array_intersect_key($r['a'], $r['b']), array_diff_key($r['a'], $r['b']),
        count(array_intersect_key($r['a'], $r['b'])), count(array_diff_key($r['a'], $r['b'])),
    ], $rows);
    $reads = array_map(fn($r) => [
        array_intersect_key($r['a'], $r['b'])['x'] ?? 'missing', array_diff_key($r['a'], $r['b'])['x'] ?? 'missing',
        array_intersect_key($r['a'], $r['b'])[2] ?? 'missing', array_diff_key($r['a'], $r['b'])[2] ?? 'missing',
        array_intersect_key($r['a'], $r['b'])['02'] ?? 'missing', array_diff_key($r['a'], $r['b'])['02'] ?? 'missing',
    ], $rows);
    $keep = array_map(static function (array $r) use ($mask): array {
        return array_intersect_key($r['a'], $mask);
    }, $rows);
    $missing = array_map(fn(array $r) => array_diff_key($mask, $r['b']), $rows);
    $intersect = 'array_intersect_key';
    $diff = 'array_diff_key';
    $bad = 0;
    foreach ($rows as $k => $r) {
        $a = $intersect($r['a'], $r['b']);
        $b = $diff($r['a'], $r['b']);
        if ($pairs[$k] !== [$a, $b, count($a), count($b)]
            || $reads[$k] !== [$a['x'] ?? 'missing', $b['x'] ?? 'missing', $a[2] ?? 'missing',
                $b[2] ?? 'missing', $a['02'] ?? 'missing', $b['02'] ?? 'missing']
            || $keep[$k] !== $intersect($r['a'], $mask) || $missing[$k] !== $diff($mask, $r['b'])) {
            ++$bad;
        }
    }
    $filtered = array_filter($rows, fn($r) => isset(array_intersect_key($r['a'], $mask)['x']));
    $key = array_find_key($rows, fn($r, $k) => $k !== 'skip' && isset(array_diff_key($r['a'], $r['b'])[2]));
    $total = array_reduce($rows, fn($s, $r) => $s + count(array_diff_key($r['a'], $mask)), 0);
    echo json_encode([$bad, array_keys($filtered), $key, $total]), "\n";
}

function sharedKeyValues(mixed $n): void
{
    $rows = [['a' => ['x' => &$n, 4 => &$n], 'b' => ['x' => null]]];
    $result = array_map(fn($r) => [
        array_intersect_key($r['a'], $r['b']), array_diff_key($r['a'], $r['b']),
        array_intersect_key($r['a'], $r['b'])['x'], array_diff_key($r['a'], $r['b'])[4],
    ], $rows);
    $n = 9;
    echo json_encode($result), "\n";
}

function main(): void
{
    $hole = [1, 2, 3, 4, 5];
    unset($hole[1], $hole[3]);
    $sets = [[], [8], $hole, ['x' => 3, 2 => 9, -7 => 2, '02' => 0], ['x' => null, '02' => 4],
        ["a\0b" => 1, '' => 8, 0 => 6, 2 => null], [1, 2, 3], ['x' => false, 'nested' => [5], -7 => 4]];
    $rows = ['skip' => ['a' => $hole, 'b' => []]];
    foreach ($sets as $a) {
        foreach ($sets as $b) {
            $rows[] = ['a' => $a, 'b' => $b];
        }
    }
    keySets([], []);
    keySets($rows, ['x' => null, 2 => false, -7 => null]);
    sharedKeyValues(7);
    $optional = [['a' => null, 'b' => [1]], ['a' => ['x' => 5]], []];
    echo json_encode(array_map(fn($r) => [
        array_diff_key($r['a'] ?? [], $r['b'] ?? []), count(array_intersect_key($r['a'] ?? [], $r['b'] ?? [])),
    ], $optional)), "\n";
    $good = ['a' => [1, 2, 'name' => 'ok'], 'b' => [null]];
    $objects = [$good, new KeySetRow()];
    echo json_encode(array_map(fn($r) => array_diff_key($r['a'], $r['b']), $objects)), "\n";
    echo json_encode(array_any($objects, fn($r, $k) => $k === 0 && isset(array_intersect_key($r['a'], $r['b'])[0]))), "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [$good, ['a' => []]];
    try {
        array_map(fn($r) => array_intersect_key($r['a'], $r['b']), $missing);
    } catch (TypeError $e) {
        echo "missing intersection\n";
    }
    try {
        array_map(fn($r) => array_diff_key($r['a'], $r['b']), $missing);
    } catch (TypeError $e) {
        echo "missing difference\n";
    }
    $short = [$good, ['a' => [], 'b' => []]];
    echo json_encode(array_map(fn($r) => array_intersect_key($r['a'], $r['b'])[0], $short)), "\n";
    echo json_encode(array_map(fn($r) => array_diff_key($r['a'], $r['b'])['name'], $short)), "\n";
    restore_error_handler();
}
?>
--EXPECT--
[0,[],null,0]
[0,[24,25,26,27,28,29,30,31,56,57,58,59,60,61,62,63],16,90]
[[{"x":9},{"4":9},7,7]]
[[[],0],[{"x":5},0],[[],0]]
get a
get b
[{"1":2,"name":"ok"},{"a":7}]
true
2 Undefined array key "b"
missing intersection
2 Undefined array key "b"
missing difference
2 Undefined array key 0
[1,null]
2 Undefined array key "name"
["ok",null]
