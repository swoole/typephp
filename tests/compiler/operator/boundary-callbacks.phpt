--TEST--
Boundary keys in callbacks preserve order, key types, references, null offsets and diagnostic order
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class BoundaryRow implements ArrayAccess
{
    public static int $deprecated = 0;
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return ['tag' => 7]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function boundaries(array $rows, string $target): void
{
    $a = array_map(fn($r) => [array_key_first($r['items']), array_key_last($r['items'])], $rows);
    $b = array_filter($rows, static function ($r) use ($target) {
        return $target === array_key_first($r['items']) || array_key_last($r['items']) === 0;
    });
    $c = array_map(fn($r) => array_key_last($r['extra'] ?? []) ?? 'none', $rows);
    $k = array_find_key($rows, fn($r, $k) => $k !== 'skip' && array_key_last($r['items']) === null);
    $sum = array_reduce($rows, fn($s, $r) => $s + (array_key_first($r['items']) === '02' ? 1 : 0), 0);
    echo json_encode([$a, array_keys($b), $c, $k, $sum]), "\n";
}

function checkValues(mixed $value): void
{
    $items = ['removed' => 2, -3 => 5, 2 => 3, 'last' => &$value, 9 => 10];
    unset($items['removed'], $items[9]);
    next($items);
    $rows = [['items' => $items], ['items' => ['02' => 2, 0 => null]]];
    $keys = array_map(fn($r) => array_key_last($r['items']), $rows);
    $first = array_map(fn($r) => $r['items'][array_key_first($r['items'])], $rows);
    $last = array_map(fn($r) => $r['items'][array_key_last($r['items'])] ?? 8, $rows);
    $value = 21;
    echo json_encode([$keys, $first, $last, key($items)]), "\n";
}

function main(): void
{
    boundaries([], '');
    boundaries([
        'skip' => ['items' => ['02' => 4, -2 => 5], 'extra' => null],
        -4 => ['items' => [0], 'extra' => [4 => null]],
        '02' => ['items' => [], 'extra' => []],
        3 => ['items' => ["x\0" => 3, '' => false]],
    ], '02');
    checkValues(9);
    $good = ['items' => ['a' => 1, 'b' => 2]];
    echo json_encode(array_map(fn($r) => array_key_last($r['items']), [$good, new BoundaryRow()])), "\n";
    echo json_encode(array_map(fn($r) => $r['other'][array_key_first($r['items'])] ?? 0,
        [['other' => ['x' => 3, 'a' => 9], 'items' => ['a' => 7]]])), "\n";
    echo json_encode(array_any([$good, []], fn($r, $k) => $k === 0 && array_key_first($r['items']) === 'a')), "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        if ($level === E_DEPRECATED && str_contains($message, 'null as an array offset')) {
            ++BoundaryRow::$deprecated;
            return true;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $empty = [$good, ['items' => []]];
    echo json_encode(array_map(fn($r) => $r['items'][array_key_last($r['items'])] ?? 42, $empty)), "\n";
    echo json_encode(array_map(fn($r) => isset($r['items'][array_key_first($r['items'])]), $empty)), "\n";
    echo json_encode(BoundaryRow::$deprecated === (PHP_VERSION_ID >= 80500 ? 2 : 0)), "\n";
    try {
        array_map(fn($r) => array_key_first($r['items']), [$good, []]);
    } catch (TypeError $e) {
        echo "missing items\n";
    }
    try {
        array_filter([$good, ['items' => false]], fn($r) => array_key_last($r['items']) !== null);
    } catch (TypeError $e) {
        echo "invalid items\n";
    }
    $objects = [['items' => new BoundaryRow(), 'keys' => ['x' => 2]]];
    echo json_encode(array_map(fn($key) => isset($key['items'][array_key_first($key['keys'])]), $objects)), "\n";
    $magic = [new BoundaryRow()];
    echo json_encode(array_map(fn($table) => $table['items'][array_key_last($table['keys'])] ?? 8, $magic)), "\n";
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],null,0]
[{"skip":["02",-2],"-4":[0,0],"02":[null,null],"3":["x\u0000",""]},["skip",-4],{"skip":"none","-4":4,"02":"none","3":"none"},"02",1]
[["last",0],[5,2],[9,8],2]
get items
["b","tag"]
[9]
true
[2,42]
[true,false]
true
2 Undefined array key "items"
missing items
invalid items
exists x
[true]
get keys
exists items
get items
[7]
