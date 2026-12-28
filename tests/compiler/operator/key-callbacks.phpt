--TEST--
Key predicates preserve numeric key conversion, null buckets, captured arrays, short circuits and error order
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class KeyRow implements ArrayAccess
{
    public function offsetExists(mixed $k): bool
    {
        echo "exists $k\n";
        return true;
    }

    public function offsetGet(mixed $k): mixed
    {
        echo "get $k\n";
        return ['x' => null];
    }

    public function offsetSet(mixed $k, mixed $v): void {}
    public function offsetUnset(mixed $k): void {}
}

function keyRows(array $rows, array $table, string $field, int $slot): void
{
    $present = array_filter($rows, fn($r) => array_key_exists($field, $r));
    $indices = array_filter($rows, static function ($r) use ($slot) { return key_exists($slot, $r['meta']); });
    $pairs = array_map(fn($r) => [array_key_exists('2', $r['meta']), key_exists('02', $r['meta'])], $rows);
    $flags = array_map(function ($r) use ($table) { return array_key_exists($r['id'], $table); }, $rows);
    $where = array_find_key($rows, fn($r, $k) => array_key_exists($k, $table) && array_key_exists('x', $r['extra'] ?? []));
    $n = array_reduce($rows, fn($s, $r) => $s + (array_key_exists($r['id'], $table) ? 1 : 0), 0);
    echo json_encode([array_keys($present), array_keys($indices), $pairs, $flags, $where, $n]), "\n";
}

function main(): void
{
    keyRows([], [], 'tag', 2);
    $rows = [
        'a' => ['id' => '2', 'tag' => null, 'meta' => [2 => null]],
        '02' => ['id' => '02', 'meta' => ['02' => false], 'extra' => null],
        -1 => ['id' => -1, 'tag' => 0, 'meta' => [-1 => null], 'extra' => ['x' => null]],
        'z' => ['id' => "x\0y", "a\0b" => null, 'meta' => []],
    ];
    keyRows($rows, [2 => null, -1 => false, "x\0y" => null], 'tag', -1);
    keyRows($rows, ['02' => 0], "a\0b", 2);
    $objects = [['meta' => ['x' => null]], new KeyRow()];
    echo json_encode(array_any($objects, fn($r, $k) => $k >= 0 && array_key_exists('x', $r['meta']))), "\n";
    echo json_encode(array_map(fn($r) => array_key_exists('x', $r['meta'] ?? []), $objects)), "\n";
    $bad = [['meta' => []], ['meta' => null]];
    try {
        echo json_encode(array_map(fn($r) => array_key_exists('x', $r['meta']), $bad)), "\n";
    } catch (TypeError $e) {
        echo "invalid table\n";
    }
    $keys = [['id' => 'tag'], ['id' => []]];
    try {
        echo json_encode(array_map(fn($r) => array_key_exists($r['id'], $r), $keys)), "\n";
    } catch (TypeError $e) {
        echo "invalid key\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [['meta' => []], []];
    try {
        echo json_encode(array_map(fn($r) => array_key_exists('x', $r['meta']), $missing)), "\n";
    } catch (TypeError $e) {
        echo "missing table\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],[],null,0]
[["a",-1],[-1],{"a":[true,false],"02":[false,true],"-1":[false,false],"z":[false,false]},{"a":true,"02":false,"-1":true,"z":true},-1,3]
[["z"],["a"],{"a":[true,false],"02":[false,true],"-1":[false,false],"z":[false,false]},{"a":false,"02":true,"-1":false,"z":false},null,1]
true
exists meta
get meta
[true,true]
invalid table
invalid key
2 Undefined array key "meta"
missing table
