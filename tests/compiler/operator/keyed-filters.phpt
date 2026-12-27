--TEST--
Keyed filters preserve mixed keys, references, captures and callback order
--FILE--
<?php
declare(strict_types=1);

class KeyedRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "exists $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return 'yes';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function byKey(array $data, int $k, string $prefix, int $index): void
{
    $a = array_filter($data, fn($k) => is_string($k) && str_starts_with($k, $prefix), ARRAY_FILTER_USE_KEY);
    $b = array_filter($data, fn($k) => is_int($k) && $k < $index, \ARRAY_FILTER_USE_KEY);
    $c = array_filter($data, fn($k) => in_array($k, [3, '03', "a\0b"], true), ARRAY_FILTER_USE_KEY);
    $d = array_filter($data, fn($k) => $k, ARRAY_FILTER_USE_KEY);
    echo json_encode([$a, $b, $c, $d, $k]), "\n";
}

function byBoth(array $rows, string $key): void
{
    $a = array_filter($rows, fn($r, $k) => $k !== $key && in_array($r['tag'], ['no', 'yes'], true), ARRAY_FILTER_USE_BOTH);
    $b = array_filter($rows, fn($r, $k) => is_string($k) || isset($r['tag']), ARRAY_FILTER_USE_BOTH);
    echo json_encode([array_keys($a), array_keys($b)]), "\n";
}

function byReference(mixed $v): void
{
    $rows = [3 => &$v, '03' => 'other'];
    $a = array_filter($rows, fn($k) => $k === 3, ARRAY_FILTER_USE_KEY);
    $b = array_filter($rows, fn($r, $k) => is_string($r) && is_int($k), ARRAY_FILTER_USE_BOTH);
    $v = 'changed';
    echo json_encode([$a, $b]), "\n";
}

function main(): void
{
    byKey([], 1, '', 4);
    byKey(['' => false, 0 => 'zero', '03' => 1, 3 => 'id', "a\0b" => 2, -4 => 3, 'a' => null], 555, 'a', 4);
    byReference('text');
    byBoth(['skip' => new KeyedRow(), 2 => ['tag' => 'no'], 'ok' => new KeyedRow()], 'skip');
    $list = [1, 6, 3, 8, 2];
    unset($list[2]);
    $out = array_filter($list, static fn(int $v, int $k): bool => $v >= 3 && $k < 4, ARRAY_FILTER_USE_BOTH);
    echo json_encode($out), "\n";
    $rows = ['a' => ['tag' => 'ok'], 'b' => false];
    try {
        $out = array_filter($rows, static fn(array $r, string $k): bool => $k === 'a' && isset($r['tag']), ARRAY_FILTER_USE_BOTH);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid row\n";
    }
    $keys = ['first' => 1, 'second' => 2];
    try {
        $out = array_filter($keys, static fn($k): bool => $k, ARRAY_FILTER_USE_KEY);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid return\n";
    }
}
?>
--EXPECT--
[[],[],[],[],1]
[{"a\u0000b":2,"a":null},{"0":"zero","3":"id","-4":3},{"03":1,"3":"id","a\u0000b":2},{"03":1,"3":"id","a\u0000b":2,"-4":3,"a":null},555]
[{"3":"changed"},{"3":"changed"}]
get tag
[[2,"ok"],["skip",2,"ok"]]
{"1":6,"3":8}
invalid row
invalid return
