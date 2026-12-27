--TEST--
Array queries preserve short circuiting, key types, owned row results and observable fallback
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class QueryAccess implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return true;
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function queries(array $rows): void
{
    $row = array_find($rows, fn($r, $k) => $r['active']);
    $key = array_find_key($rows, fn($r, $k) => $r['active']);
    $any = array_any($rows, fn($r, $k) => $r['active']);
    $all = array_all($rows, fn($r, $k) => !$r['active']);
    echo json_encode([$row, $key, $any, $all]), "\n";
}

function queryKeys(array $rows): void
{
    $a = array_find_key($rows, static fn(array $r, $k): bool => $k === '02');
    $b = array_find_key($rows, fn($r, $k) => $k < 0);
    $c = array_find($rows, fn($r, $k) => $k === 0 && $r['meta']['ok']);
    $d = array_any($rows, fn($r, $k) => $k === 'last' || isset($r['tag']));
    echo json_encode([$a, $b, $c, $d]), "\n";
    $c['meta']['ok'] = false;
    echo json_encode($rows[0]), "\n";
}

function queryTypes(array $rows): void
{
    try {
        $key = array_find_key($rows, static fn(array $r, int $k): bool => $r['ok']);
        echo json_encode($key), "\n";
    } catch (TypeError $e) {
        echo "type error\n";
    }
}

function queryShortCircuit(array $rows): void
{
    $any = array_any($rows, fn($r, $k) => $k > 0 && $r['active']);
    $all = array_all($rows, fn($r, $k) => $k === 0 || $r['active']);
    echo json_encode([$any, $all]), "\n";
}

function queryReference(mixed $row): void
{
    $rows = [['active' => false], &$row];
    $found = array_find($rows, fn($r, $k) => $r['active']);
    $row['active'] = false;
    echo json_encode([$found, $row]), "\n";
}

function main(): void
{
    queries([]);
    queries([['active' => false], ['active' => null]]);
    queries([['active' => true], new QueryAccess()]);
    queries([9 => ['active' => false], 'code' => ['active' => true]]);
    queries([['active' => false], new QueryAccess(), new QueryAccess()]);
    queryKeys([-3 => [], 0 => ['meta' => ['ok' => true]], '02' => [], 'last' => []]);
    queryTypes([['ok' => true], 'bad' => ['ok' => true]]);
    queryTypes([['ok' => false], 'bad' => ['ok' => true]]);
    queryTypes([['ok' => false], 42]);
    queryReference(['active' => true]);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    queries([['active' => false], [], ['active' => true]]);
    queryShortCircuit([[], [], ['active' => true]]);
    restore_error_handler();
}
?>
--EXPECT--
[null,null,false,true]
[null,null,false,true]
[{"active":true},0,true,false]
[{"active":true},"code",true,false]
get active
get active
get active
get active
[{},1,true,false]
["02",-3,{"meta":{"ok":true}},true]
{"meta":{"ok":true}}
0
type error
type error
[{"active":true},{"active":false}]
Undefined array key "active"
Undefined array key "active"
Undefined array key "active"
Undefined array key "active"
[{"active":true},2,true,false]
Undefined array key "active"
Undefined array key "active"
[true,false]
