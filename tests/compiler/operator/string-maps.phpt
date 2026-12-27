--TEST--
String maps own trimmed and sliced fields, preserve byte boundaries and evaluate overloaded reads once
--FILE--
<?php
declare(strict_types=1);

final class MapRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return true;
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'meta') { return ['name' => '  xyz ']; }
        return '  tag ';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function mapFields(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = ltrim($row['meta']['name']);
        $out[] = rtrim($row['alias'] ?? " x ");
        $out[] = substr($row['meta']['name'], -4, -1);
        $out[] = substr($row['alias'] ?? 'fallback', 0, 5);
        $out[] = substr($row['meta']['name'], 1, 0);
        $out[] = substr($row['alias'] ?? '', -100);
        $out[] = substr($row['meta']['name'], 100);
    }
    return $out;
}

function main(): void
{
    $rows = [
        ['meta' => ['name' => " \0\tA\0b \r"], 'alias' => " a\0b\0\n"],
        ['meta' => ['name' => 'a'], 'alias' => null],
        ['meta' => ['name' => '']],
        ['meta' => ['name' => '   '], 'alias' => '0'],
        ['meta' => ['name' => '1234567'], 'alias' => 'unchanged'],
    ];
    echo json_encode(mapFields($rows)), "\n";
    echo json_encode(mapFields([new MapRow()])), "\n";
    $data = [['name' => '  north  '], ['name' => 'west ']];
    $original = $data;
    foreach ($data as $i => $row) {
        $data[$i]['name'] = ltrim($row['name']);
        $data[$i]['copy'] = substr($row['name'] ?? '', 0, 50);
        $data[$i]['short'] = rtrim($row['name'], ' t');
    }
    echo json_encode([$data, $original]), "\n";
    foreach ([['meta' => ['name' => []], 'alias' => []]] as $row) {
        try {
            echo ltrim($row['meta']['name']);
        } catch (TypeError $e) { echo "trim error\n"; }
        try {
            echo substr($row['alias'] ?? '', -1);
        } catch (TypeError $e) { echo "slice error\n"; }
    }
}
?>
--EXPECT--
["A\u0000b \r"," a\u0000b","\u0000b "," a\u0000b\u0000",""," a\u0000b\u0000\n","","a"," x","","fallb","","","",""," x","","fallb","","","","","0","  ","0","","0","","1234567","unchanged","456","uncha","","unchanged",""]
get(meta) has(alias) get(alias) get(meta) has(alias) get(alias) get(meta) has(alias) get(alias) get(meta) ["xyz ","  tag","xyz","  tag","","  tag ",""]
[[{"name":"north  ","copy":"  north  ","short":"  north"},{"name":"west ","copy":"west ","short":"wes"}],[{"name":"  north  "},{"name":"west "}]]
trim error
slice error
