--TEST--
Array callback string predicates preserve binary strings, short circuits and fallback reads
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class ProbeRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "exists $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return 'app.js';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function stringChecks(array $values, string $needle): void
{
    $a = array_filter($values, static fn(string $v): bool => str_contains($v, "\0"));
    $b = array_map(fn($v) => str_ends_with($v, $needle), $values);
    $c = array_map(fn($v) => [str_contains($v, ''), str_starts_with($v, ''), str_ends_with($v, '')], $values);
    $d = array_find_key($values, fn($v, $k) => is_string($k) && str_starts_with($k, 'k:'));
    echo json_encode([array_keys($a), $b, $c, $d]), "\n";
}

function checkRefs(mixed $s): void
{
    stringChecks([&$s, 'k:ref' => 'app.js'], '.js');
    $rows = [['file' => &$s], new ProbeRow()];
    echo json_encode(array_map(fn($r) => str_ends_with($r['file'], '.js'), $rows)), "\n";
    echo json_encode(array_filter($rows, fn($r) => !str_contains($r['file'] ?? '', '.'))), "\n";
}

function main(): void
{
    stringChecks([], '');
    stringChecks([7 => '', 'k:first' => "a\0b", '08' => 'A', -2 => "ab\0"], "\0b");
    checkRefs("x\0.js");
    $rows = [['file' => 'api/x'], ['file' => null], [], ['file' => 'api/'], ['file' => 'API/x']];
    $list = array_filter($rows, fn($r) => str_starts_with($r['file'] ?? '', 'api/') && !str_ends_with($r['file'], '/'));
    $labels = array_map(fn($r) => str_contains($r['file'] ?? 'n/a', '/') ? 'path' : 'name', $rows);
    echo json_encode([array_keys($list), $labels]), "\n";
    $query = ['hit' => ['file' => 'app.js'], new ProbeRow()];
    echo json_encode(array_find_key($query, fn($r, $k) => str_ends_with($r['file'], '.js'))), "\n";
    $deep = [['meta' => ['file' => 'app.js']], ['meta' => null], []];
    echo json_encode(array_map(fn($r) => str_contains($r['meta']['file'] ?? '-', '.'), $deep)), "\n";
    $bad = ['app', []];
    try {
        $out = array_map(fn($v) => str_contains($v, ''), $bad);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid input\n";
    }
    try {
        $out = array_filter($bad, fn(string $v) => str_ends_with($v, 'p'));
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid parameter\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    try {
        $missing = [['file' => 'abc'], []];
        echo json_encode(array_map(fn($r) => str_starts_with($r['file'], 'a'), $missing)), "\n";
    } catch (TypeError $e) {
        echo "missing field\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],null]
[["k:first",-2],{"7":false,"k:first":true,"08":false,"-2":false},{"7":[true,true,true],"k:first":[true,true,true],"08":[true,true,true],"-2":[true,true,true]},"k:first"]
[[0],{"0":true,"k:ref":true},{"0":[true,true,true],"k:ref":[true,true,true]},"k:ref"]
get file
[true,true]
exists file
get file
[]
[[0],["path","path","path","path","path"]]
"hit"
[true,false,false]
invalid input
invalid parameter
2 Undefined array key "file"
missing field
