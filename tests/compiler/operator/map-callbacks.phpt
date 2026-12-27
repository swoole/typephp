--TEST--
Row maps preserve keys, value snapshots, string bytes and callback fallback
--FILE--
<?php
declare(strict_types=1);

class MapAccess implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return ' A ';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function mapFields(array $rows): void
{
    echo json_encode(array_map(static fn(array $r): int => $r['id'], $rows)), "\n";
    echo json_encode(array_map(fn($r) => $r['label'] ?? 'none', $rows)), "\n";
    echo json_encode(array_map(fn($r) => $r['info']['n'] ?? 0, $rows)), "\n";
    echo json_encode(array_map(fn($r) => trim($r['name']), $rows)), "\n";
    echo json_encode(array_map(fn($r) => strlen($r['name']), $rows)), "\n";
    echo json_encode(array_map(static fn(array $r): string => strtoupper($r['info']['city']), $rows)), "\n";
    echo json_encode(array_map(fn($r) => $r['id'] + 1, $rows)), "\n";
    echo json_encode(array_map(fn($r) => $r['id'] * $r['price'], $rows)), "\n";
}

function mapFallback(array $rows): void
{
    echo json_encode(array_map(fn($r) => $r['name'], $rows)), "\n";
    echo json_encode(array_map(fn($r) => $r['name'] ?? 'unknown', $rows)), "\n";
}

function mapReference(mixed $name, mixed $row): void
{
    $rows = [['name' => &$name], ['name' => 'B']];
    $values = array_map(fn($r) => $r['name'], $rows);
    $name = 'changed';
    echo json_encode($values), "\n";
    $more = [['name' => 'X'], &$row];
    echo json_encode(array_map(fn($r) => strtolower($r['name']), $more)), "\n";
}

function mapCopies(array $rows): void
{
    $out = array_map(fn($r) => $r['info'], $rows);
    $out[0]['qty'] = 7;
    echo json_encode([$rows, $out]), "\n";
}

function mapNumbers(array $rows): void
{
    $values = array_map(fn($r) => $r['n'] + 1, $rows);
    echo $values[0], ' ', gettype($values[1]), "\n";
}

function mapTyped(array $rows): void
{
    try {
        echo json_encode(array_map(static fn(array $r): int => $r['id'], $rows)), "\n";
    } catch (TypeError $e) {
        echo "type error\n";
    }
}

function main(): void
{
    set_error_handler(static function (int $type, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    mapFields([
        'start' => ['id' => 1, 'price' => 2, 'label' => null, 'name' => " \0A\0b ", 'info' => ['city' => 'a']],
        7 => ['id' => 4, 'price' => 7, 'name' => '0', 'info' => ['n' => 12, 'city' => "b\0x"]],
        -1 => ['id' => 2, 'price' => 3, 'label' => '', 'name' => "\t", 'info' => ['city' => "\xc3\xa9"]],
    ]);
    mapFallback([['name' => 'ok'], new MapAccess(), ['name' => null]]);
    mapFallback([['name' => 'ok'], [], ['name' => 0]]);
    mapCopies([['info' => ['qty' => 2]]]);
    mapReference('A', ['name' => 'C']);
    mapNumbers([['n' => 1], ['n' => PHP_INT_MAX]]);
    mapNumbers([['n' => 1], ['n' => '2']]);
    mapTyped([]);
    mapTyped([['id' => 1], ['id' => '2']]);
    mapTyped([['id' => 1], 0]);
    restore_error_handler();
}
?>
--EXPECT--
{"start":1,"7":4,"-1":2}
{"start":"none","7":"none","-1":""}
{"start":0,"7":12,"-1":0}
{"start":"A\u0000b","7":"0","-1":""}
{"start":6,"7":1,"-1":1}
{"start":"A","7":"B\u0000X","-1":"\u00e9"}
{"start":2,"7":5,"-1":3}
{"start":2,"7":28,"-1":6}
get name
["ok"," A ",null]
has name
get name
["ok"," A ","unknown"]
Undefined array key "name"
["ok",null,0]
["ok","unknown",0]
[[{"info":{"qty":2}}],[{"qty":7}]]
["A","B"]
["x","c"]
2 double
2 integer
[]
type error
type error
