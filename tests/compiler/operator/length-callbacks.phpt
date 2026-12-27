--TEST--
Length predicates compare signed byte lengths and preserve short circuits, fallback reads and key types
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class LengthOffset implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "exists $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return 'long';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function compareLengths(array $strings, array $rows, int $min): void
{
    $kept = array_filter($strings, fn(string $s): bool => strlen($s) > $min);
    $keys = array_filter($strings, static fn(string $k): bool => strlen($k) === 3, ARRAY_FILTER_USE_KEY);
    $mask = array_map(static function ($r) use ($min) {
        return $min <= strlen($r['note'] ?? '');
    }, $rows);
    $same = array_map(fn($r) => strlen($r['name']) == strlen($r['note'] ?? ''), $rows);
    $n = array_reduce($rows, fn($s, $r) => $s + (strlen($r['name']) !== strlen($r['note'] ?? '') ? 1 : 0), 0);
    echo json_encode([array_keys($kept), array_keys($keys), $mask, $same, $n]), "\n";
}

function main(): void
{
    $strings = ['foo' => "x\0y", 'ab' => '', 'bar' => "\xc3\xa9", 'abcd' => '0'];
    $rows = [['name' => 'foo', 'note' => "a\0b"], ['name' => "\xc3\xa9", 'note' => null], ['name' => '']];
    compareLengths([], [], 0);
    compareLengths($strings, $rows, -1);
    compareLengths($strings, $rows, 2);
    $dynamic = ['first' => ['name' => 'x'], 'second' => new LengthOffset()];
    $first = array_find_key($dynamic, fn($r, $k) => strlen($r['name']) === 1 && $k !== '');
    $second = array_find_key($dynamic, fn($r, $k) => strlen($r['name'] ?? '') > 2 && $k !== '');
    echo json_encode([$first, $second]), "\n";
    $bad = [['name' => 'x'], ['name' => []]];
    $out = array_filter($bad, fn($r, $k) => $k === 0 && strlen($r['name']) < 2, ARRAY_FILTER_USE_BOTH);
    echo json_encode($out), "\n";
    try {
        $out = array_map(fn($r) => strlen($r['name']) === 1, $bad);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    try {
        $missing = [['name' => 'x'], []];
        $out = array_map(fn($r) => strlen($r['name']) === 1, $missing);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "missing\n";
    }
    try {
        $nested = [['meta' => ['name' => 'x']], ['meta' => []]];
        $out = array_filter($nested, fn($r) => strlen($r['meta']['name']) > 0);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "nested\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],[],0]
[["foo","ab","bar","abcd"],["foo","bar"],[true,true,true],[true,false,true],1]
[["foo"],["foo","bar"],[true,false,false],[true,false,true],1]
exists name
get name
["first","second"]
[{"name":"x"}]
invalid
2 Undefined array key "name"
missing
2 Undefined array key "name"
nested
