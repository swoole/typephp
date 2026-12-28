--TEST--
Split callbacks preserve zero and empty tokens, binary separators, limits, fallback warnings and short circuits
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class SplitRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return 'a:x:y'; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function splitRows(array $rows): void
{
    $a = array_filter($rows, fn($r) => isset(explode(':', $r['path'])[1]));
    $b = array_filter($rows, fn($r) => empty(explode(':', $r['path'])[1]));
    $c = array_map(fn($r) => [explode(':', $r['path'], 2)[1] ?? '-', explode(':', $r['path'], -1)[1] ?? null], $rows);
    $d = array_map(static function ($r) { return explode(':', $r['path'], 0)[1] ?? 'none'; }, $rows);
    $e = array_map(fn($r) => explode("a\0", $r['note'] ?? '')[1] ?? '-', $rows);
    $k = array_find_key($rows, fn($r, $key) => '0' === (explode(':', $r['path'])[1] ?? '') && $key !== 'x');
    $n = array_reduce($rows, fn($s, $r) => $s + ((explode(':', $r['path'], -2)[0] ?? '') === 'a' ? 1 : 0), 0);
    echo json_encode([array_keys($a), array_keys($b), $c, $d, $e, $k, $n]), "\n";
}

function main(): void
{
    splitRows([]);
    $rows = [
        'a' => ['path' => 'a::b', 'note' => "xa\0onea\0two"],
        -2 => ['path' => 'b:0', 'note' => null],
        'x' => ['path' => 'c:'],
        7 => ['path' => '', 'note' => "a\0"],
        '02' => ['path' => "a:x\0y:z:", 'note' => "a\x000"],
    ];
    splitRows($rows);
    $objects = [['path' => 'a:b'], new SplitRow()];
    echo json_encode(array_map(fn($r) => explode(':', $r['path'], 2)[1] ?? '-', $objects)), "\n";
    $bad = [['path' => 'a:b'], ['path' => []]];
    echo json_encode(array_any($bad, fn($r, $k) => $k >= 0 && isset(explode(':', $r['path'])[1]))), "\n";
    try {
        echo json_encode(array_map(fn($r) => explode(':', $r['path'], 1)[2] ?? 'none', $bad)), "\n";
    } catch (TypeError $e) {
        echo "invalid input\n";
    }
    try {
        echo json_encode(array_map(fn($r) => explode('', $r['path'])[0], $rows)), "\n";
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
    $missing = [['path' => 'x:y'], ['path' => 'z']];
    echo json_encode(array_map(fn($r) => explode(':', $r['path'])[1], $missing)), "\n";
    $missing = [['path' => 'x:y'], []];
    try {
        echo json_encode(array_map(fn($r) => explode(':', $r['path'])[1] ?? '-', $missing)), "\n";
    } catch (TypeError $e) {
        echo "missing input\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],[],[],null,0]
[["a",-2,"x","02"],["a",-2,"x",7],{"a":[":b",""],"-2":["0",null],"x":["",null],"7":["-",null],"02":["x\u0000y:z:","x\u0000y"]},{"a":"none","-2":"none","x":"none","7":"none","02":"none"},{"a":"one","-2":"-","x":"-","7":"","02":"0"},-2,2]
get path
["b","x:y"]
true
invalid input
empty separator
2 Undefined array key 1
["y",null]
2 Undefined array key "path"
missing input
