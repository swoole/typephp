--TEST--
Row joins preserve bytes, integer limits, overloaded read order and conversion errors
--FILE--
<?php
declare(strict_types=1);

final class JoinRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return true;
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'meta') { return ['name' => ' XYZ ']; }
        return ' tag ';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

final class JoinLabel
{
    public function __toString(): string
    {
        echo "cast ";
        return 'label';
    }
}

function rowLabels(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = $row['id'] . "\0" . trim($row['meta']['name']);
        $out[] = '<' . ($row['alias'] ?? 'none') . ':' . $row['id'] . '>';
        $out[] = strtolower($row['meta']['name']) . strtoupper($row['meta']['name']);
        $out[] = ltrim($row['meta']['name']) . '-' . rtrim($row['meta']['name']);
    }
    return $out;
}

function main(): void
{
    $rows = [
        ['id' => PHP_INT_MIN, 'meta' => ['name' => " \0A\0b\t"], 'alias' => 0],
        ['id' => PHP_INT_MAX, 'meta' => ['name' => "\xe4\xb8\xad\xe6\x96\x87 C"], 'alias' => null],
        ['id' => -1, 'meta' => ['name' => '']],
        ['id' => false, 'meta' => ['name' => '  '], 'alias' => new JoinLabel()],
        ['id' => 1.5, 'meta' => ['name' => 'a'], 'alias' => true],
    ];
    echo json_encode(rowLabels($rows)), "\n";
    echo json_encode(rowLabels([new JoinRow()])), "\n";
    $data = [['key' => 'a', 'name' => ' Bob '], ['key' => 1, 'name' => 'Tim']];
    $original = $data;
    foreach ($data as $row) {
        $data[$row['key']] = 'hi ' . trim($row['name']);
    }
    echo json_encode([$data, $original]), "\n";
    foreach ([['name' => []]] as $row) {
        try {
            echo 'x' . trim($row['name']);
        } catch (TypeError $e) { echo "trim error\n"; }
    }
}
?>
--EXPECT--
cast ["-9223372036854775808\u0000A\u0000b","<0:-9223372036854775808>"," \u0000a\u0000b\t \u0000A\u0000B\t","A\u0000b\t- \u0000A\u0000b","9223372036854775807\u0000\u4e2d\u6587 C","<none:9223372036854775807>","\u4e2d\u6587 c\u4e2d\u6587 C","\u4e2d\u6587 C-\u4e2d\u6587 C","-1\u0000","<none:-1>","","-","\u0000","<label:>","    ","-","1.5\u0000a","<1:1.5>","aA","a-a"]
get(id) get(meta) has(alias) get(alias) get(id) get(meta) get(meta) get(meta) get(meta) [" tag \u0000XYZ","< tag : tag >"," xyz  XYZ ","XYZ - XYZ"]
[{"0":{"key":"a","name":" Bob "},"1":"hi Tim","a":"hi Bob"},[{"key":"a","name":" Bob "},{"key":1,"name":"Tim"}]]
trim error
