--TEST--
Split counts and byte lengths in callbacks preserve limits, binary data, argument errors and short circuits
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class SizeRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return 'a:xy:z'; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function splitSizes(array $rows): void
{
    $a = array_filter($rows, fn($r) => count(explode(':', $r['path'])) > 1);
    $b = array_map(fn($r) => [
        sizeof(explode(':', $r['path'], 0)),
        count(explode(':', $r['path'], -2)),
        strlen(explode(':', $r['path'], 2)[1] ?? 'na'),
        strlen(explode(':', $r['path'], -1)[1] ?? "x\0y"),
    ], $rows);
    $c = array_map(static function ($r) { return count(explode("a\0", $r['note'] ?? '')); }, $rows);
    $d = array_map(fn($r) => strlen(explode("a\0", $r['note'] ?? '')[1] ?? '-'), $rows);
    $key = array_find_key($rows, fn($r, $k) => $k !== 'skip' && strlen(explode(':', $r['path'])[0]) < strlen(explode(':', $r['path'])[1] ?? ''));
    $total = array_reduce($rows, fn($n, $r) => $n + strlen(explode(':', $r['path'], 2)[1] ?? '') + count(explode(':', $r['path'], 2)), 0);
    echo json_encode([array_keys($a), $b, $c, $d, $key, $total]), "\n";
}

function main(): void
{
    splitSizes([]);
    splitSizes([
        'skip' => ['path' => ':zero:', 'note' => "xa\0onea\0two"],
        7 => ['path' => 'x:0', 'note' => null],
        -2 => ['path' => "a:\xc3\xa9:\0", 'note' => "a\0\0"],
        '02' => ['path' => 'a::b:'],
        20 => ['path' => '', 'note' => "a\0"],
    ]);
    $keys = ['a' => 1, 'a:b' => 2, 'a::' => 3, 'a:xy' => 4];
    echo json_encode(array_keys(array_filter($keys, fn($k) => count(explode(':', $k)) === 2, ARRAY_FILTER_USE_KEY))), "\n";
    echo json_encode(array_find_key($keys, fn($v, $k) => $v > 1 && strlen(explode(':', $k)[1] ?? '') > 1)), "\n";
    $fields = ['a:b', 'b', 'a:', '', 'a:xy:0'];
    echo json_encode(array_map(fn($v) => count(explode(':', $v, -1)) + strlen(explode(':', $v, 2)[1] ?? '-'), $fields)), "\n";
    $rows = [['path' => 'a:b'], new SizeRow()];
    echo json_encode(array_map(fn($r) => count(explode(':', $r['path'])), $rows)), "\n";
    echo json_encode(array_map(fn($r) => strlen(explode(':', $r['path'])[1] ?? ''), $rows)), "\n";
    $bad = [['path' => 'a:b'], ['path' => []]];
    echo json_encode(array_any($bad, fn($r, $k) => $k >= 0 && count(explode(':', $r['path'])) > 1)), "\n";
    try {
        array_map(fn($r) => count(explode(':', $r['path'], 1)), $bad);
    } catch (TypeError $e) {
        echo "invalid count input\n";
    }
    try {
        array_map(fn($r) => strlen(explode(':', $r['path'], 1)[1] ?? '-'), $bad);
    } catch (TypeError $e) {
        echo "invalid length input\n";
    }
    try {
        array_map(fn($r) => count(explode('', $r['path'])), $rows);
    } catch (ValueError $e) {
        echo "empty separator\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [['path' => 'x:y'], []];
    try {
        array_map(fn($r) => strlen(explode(':', $r['path'])[1] ?? ''), $missing);
    } catch (TypeError $e) {
        echo "missing input\n";
    }
    try {
        array_map(fn($r) => count(explode(':', $r['path'])), $missing);
    } catch (TypeError $e) {
        echo "missing count input\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],[],null,0]
[["skip",7,-2,"02"],{"skip":[1,1,5,4],"7":[1,0,1,3],"-2":[1,1,4,2],"02":[1,2,3,0],"20":[1,0,2,3]},{"skip":3,"7":1,"-2":2,"02":1,"20":2},{"skip":3,"7":1,"-2":1,"02":1,"20":0},-2,22]
["a:b","a:xy"]
"a:xy"
[2,1,1,1,6]
get path
[2,3]
get path
[1,2]
true
invalid count input
invalid length input
empty separator
2 Undefined array key "path"
missing input
2 Undefined array key "path"
missing count input
