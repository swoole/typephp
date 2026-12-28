--TEST--
Slice callbacks preserve key order, references, range bounds, defaults, diagnostics and evaluation order
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class SliceRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return $key === 'items' ? [1, 2, 3] : 1; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkSlices(array $rows, int $start, int $length): int
{
    $lists = array_map(fn($r): array => array_slice($r['items'], $start, $length), $rows);
    $keys = array_map(static function ($r) use ($start, $length): array {
        return array_slice($r['items'], $start, $length, true);
    }, $rows);
    $sizes = array_map(fn($r) => count(array_slice($r['items'], $start, $length)), $rows);
    $values = array_map(fn($r) => array_slice($r['items'], $start, $length)[0] ?? 'none', $rows);
    $slice = 'array_slice';
    $bad = 0;
    foreach ($rows as $k => $r) {
        $expected = $slice($r['items'], $start, $length);
        if ($lists[$k] !== $expected || $keys[$k] !== $slice($r['items'], $start, $length, true)
            || $sizes[$k] !== count($expected) || $values[$k] !== ($expected[0] ?? 'none')) {
            ++$bad;
        }
    }
    return $bad;
}

function references(mixed $v): void
{
    $rows = [['items' => [3, &$v]], ['items' => ['02' => 'x', -4 => &$v]]];
    $parts = array_map(fn($r) => array_slice($r['items'], -1), $rows);
    $kept = array_map(fn($r) => array_slice($r['items'], 1, null, true), $rows);
    $read = array_map(fn($r) => array_slice($r['items'], -1)[0] ?? 0, $rows);
    $v = 9;
    echo json_encode([$parts, $kept, $read]), "\n";
}

function main(): void
{
    $holes = [0, 4, 8, 11];
    unset($holes[0], $holes[2]);
    $rows = [
        -2 => ['items' => []],
        '02' => ['items' => [0, null, 3, 7], 'extra' => null],
        'a' => ['items' => $holes, 'extra' => [0, 2]],
        6 => ['items' => ['x' => 0, 4 => 5, '02' => false, -1 => 8, 9 => 'a']],
    ];
    $bad = 0;
    foreach ([PHP_INT_MIN, -6, -2, 0, 1, 4, PHP_INT_MAX] as $start) {
        foreach ([PHP_INT_MIN, -4, -1, 0, 1, 3, PHP_INT_MAX] as $length) {
            $bad += checkSlices($rows, $start, $length);
        }
    }
    echo "mismatches ", $bad, "\n";
    references(7);
    $extra = array_map(fn($r) => array_slice($r['extra'] ?? [], 1), $rows);
    $keep = array_filter($rows, fn($r) => isset(array_slice($r['items'], 1)[0]));
    $k = array_find_key($rows, fn($r, $k) => $k !== -2 && count(array_slice($r['items'], -2)) === 2);
    echo json_encode([$extra, array_keys($keep), $k]), "\n";
    $good = ['items' => [5, 7, 11], 'offset' => 0, 'size' => 2];
    $data = [$good, ['items' => []], ['items' => [1, 2, 3]]];
    $sum = array_reduce($data, fn($s, $r) => $s + array_sum(array_slice($r['items'], 0, 2)), 0);
    $product = array_map(fn($r) => array_product(array_slice($r['items'], -2)), $data);
    echo json_encode([$sum, $product]), "\n";
    $big = [$good, ['items' => [PHP_INT_MAX, 2]], ['items' => [1.5, 3]]];
    $a = array_map(fn($r) => array_sum(array_slice($r['items'], 0, 2)), $big);
    $b = array_map(fn($r) => array_product(array_slice($r['items'], 0, 2)), $big);
    echo json_encode([$a[0], $b[0], is_float($a[1]), is_float($b[1]), $a[2], $b[2]]), "\n";
    $objects = [$good, new SliceRow()];
    echo json_encode(array_map(fn($r) => array_slice($r['items'], $r['offset'], $r['size']), $objects)), "\n";
    echo json_encode(array_any($objects, fn($r, $k) => $k === 0 && count(array_slice($r['items'], 1)) > 0)), "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [$good, []];
    try {
        array_map(fn($r) => array_slice($r['items'], 1), $missing);
    } catch (TypeError $e) {
        echo "missing items\n";
    }
    try {
        array_map(fn($r) => count(array_slice($r['items'], $r['offset'])), $missing);
    } catch (TypeError $e) {
        echo "missing bounds\n";
    }
    $short = [$good, ['items' => []]];
    echo json_encode(array_map(fn($r) => array_slice($r['items'], 1)[0], $short)), "\n";
    restore_error_handler();
}
?>
--EXPECT--
mismatches 0
[[[9],[9]],[{"1":9},{"-4":9}],[7,7]]
[{"-2":[],"02":[],"a":[2],"6":[]},["a",6],"02"]
[15,[77,1,6]]
[12,35,true,true,4.5,4.5]
get items
get offset
get size
[[5,7],[2]]
true
2 Undefined array key "items"
missing items
2 Undefined array key "items"
2 Undefined array key "offset"
missing bounds
2 Undefined array key 0
[7,null]
