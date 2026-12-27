--TEST--
Mapped string concatenation preserves keys, binary data and observable conversions
--FILE--
<?php
declare(strict_types=1);

class ReadLabel implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has $key\n";
        return false;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return $key === 'id' ? 8 : 'reader';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

class LabelText
{
    public function __toString(): string
    {
        echo "convert\n";
        return 'object';
    }
}

function mapNames(array $rows): void
{
    $names = array_map(static fn(array $r): string => trim($r['name']) . "\0" . strtoupper($r['code']), $rows);
    $pairs = array_map(fn($r) => "{$r['meta']['x']}:{$r['id']}", $rows);
    $records = array_map(fn($r) => ['id' => $r['id'], 'url' => '/' . ($r['tag'] ?? 'none') . '/' . $r['id']], $rows);
    echo json_encode([$names, $pairs, $records]), "\n";
}

function labels(array $rows): void
{
    $out = array_map(fn($r) => $r['name'] . ':' . $r['id'] . '/' . ($r['tag'] ?? '-'), $rows);
    echo json_encode($out), "\n";
}

function main(): void
{
    mapNames([]);
    mapNames([
        4 => ['name' => ' Ann ', 'code' => 'ab', 'meta' => ['x' => -9], 'id' => PHP_INT_MIN],
        'key' => ['name' => " a\0b ", 'code' => '', 'meta' => ['x' => 0], 'id' => 1, 'tag' => null],
        0 => ['name' => '', 'code' => 'Cd', 'meta' => ['x' => 'z'], 'id' => PHP_INT_MAX, 'tag' => 'x'],
    ]);
    $items = [-1, 0, 2];
    echo json_encode(array_map(static fn(int $v): string => "id=$v", $items)), "\n";
    $ok = ['name' => 'first', 'id' => 3, 'tag' => 'test'];
    labels([$ok, new ReadLabel()]);
    labels([$ok, ['name' => new LabelText(), 'id' => 9]]);
    labels([$ok, ['name' => false, 'id' => 1.5, 'tag' => true]]);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    labels([$ok, ['name' => 'last']]);
    restore_error_handler();
    try {
        mapNames([['name' => 'ok', 'code' => 'aa'], new ReadLabel()]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
[[],[],[]]
[{"4":"Ann\u0000AB","key":"a\u0000b\u0000","0":"\u0000CD"},{"4":"-9:-9223372036854775808","key":"0:1","0":"z:9223372036854775807"},{"4":{"id":-9223372036854775808,"url":"\/none\/-9223372036854775808"},"key":{"id":1,"url":"\/none\/1"},"0":{"id":9223372036854775807,"url":"\/x\/9223372036854775807"}}]
["id=-1","id=0","id=2"]
get name
get id
has tag
["first:3\/test","reader:8\/-"]
convert
["first:3\/test","object:9\/-"]
["first:3\/test",":1.5\/1"]
2 Undefined array key "id"
["first:3\/test","last:\/-"]
type error
