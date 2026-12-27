--TEST--
Array callback type checks preserve missing key diagnostics, references and short-circuiting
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
        return 5;
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function valueChecks(array $values): void
{
    $a = array_filter($values, fn($v) => is_string($v) || is_int($v));
    $b = array_map(fn($v) => is_numeric($v), $values);
    $c = array_map(fn($v) => is_string($v) ? strlen($v) : 0, $values);
    $first = array_find_key($values, fn($v, $k) => is_string($k) && is_array($v));
    $last = array_all($values, fn($v, $k) => is_int($k) || is_scalar($v));
    echo json_encode([$a, $b, $c, $first, $last]), "\n";
}

function fieldChecks(array $rows): void
{
    $a = array_filter($rows, fn($r) => is_int($r['n']) && $r['n'] > 0);
    $b = array_map(fn($r) => is_null($r['n'] ?? null), $rows);
    $c = array_map(fn($r) => is_null($r['n']), $rows);
    echo json_encode([array_keys($a), $b, $c]), "\n";
}

function findTyped(array $rows): void
{
    $key = array_find_key($rows, fn($r, $k) => is_int($r['n']));
    $some = array_any($rows, fn($r, $k) => is_int($r['n'] ?? null));
    $all = array_all($rows, fn($r, $k) => !is_int($r['n']));
    echo json_encode([$key, $some, $all]), "\n";
}

function checkRefs(mixed $n): void
{
    valueChecks([&$n, '02' => ' 42 ', 'negative' => '-2', false, '0x10', '']);
    fieldChecks([['n' => &$n], ['n' => '0'], ['n' => null], ['n' => -8]]);
}

function main(): void
{
    valueChecks([]);
    valueChecks([7 => 1, 'word' => "a\0b", -1 => null, 'list' => [], 12 => '1e3', 15 => true, 20 => 1.5]);
    checkRefs(4);
    fieldChecks([['n' => 1], new ProbeRow()]);
    findTyped(['hit' => ['n' => 2], new ProbeRow()]);
    findTyped([['n' => '3'], new ProbeRow()]);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    fieldChecks([['n' => 8], []]);
    $nested = [['meta' => ['x' => 1]], ['meta' => []], [], ['meta' => null]];
    echo json_encode(array_map(fn($r) => is_int($r['meta']['x']), $nested)), "\n";
    echo json_encode(array_map(fn($r) => is_null($r['meta']['x'] ?? null), $nested)), "\n";
    restore_error_handler();
    $mixed = [['n' => 2], false];
    try {
        $out = array_filter($mixed, static fn(array $r): bool => is_int($r['n']));
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid row\n";
    }
}
?>
--EXPECTF--
[[],[],[],null,true]
[{"7":1,"word":"a\u0000b","12":"1e3"},{"7":true,"word":false,"-1":false,"list":false,"12":true,"15":false,"20":true},{"7":0,"word":3,"-1":0,"list":0,"12":3,"15":0,"20":0},"list",false]
[{"0":4,"02":" 42 ","negative":"-2","2":"0x10","3":""},{"0":true,"02":true,"negative":true,"1":false,"2":false,"3":false},{"0":0,"02":4,"negative":2,"1":0,"2":4,"3":0},null,true]
[[0],[false,false,true,false],[false,false,true,false]]
get n
get n
exists n
get n
get n
[[0,1],[false,false],[false,false]]
["hit",true,false]
get n
exists n
get n
get n
[1,true,false]
2 Undefined array key "n"
2 Undefined array key "n"
[[0],[false,true],[false,true]]
2 Undefined array key "x"
2 Undefined array key "meta"
2 Trying to access array offset on %r(value of type )?%rnull
2 Trying to access array offset on %r(value of type )?%rnull
[true,false,false,false]
[false,true,true,true]
invalid row
