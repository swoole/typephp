--TEST--
Row appends preserve shared buffers, conversions, callback order and the result of .=
--FILE--
<?php
declare(strict_types=1);

final class AppendLabel
{
    public function __toString(): string
    {
        echo "cast ";
        return 'label';
    }
}

final class AppendRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return true;
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'meta') { return ['name' => ' META ']; }
        if ($key === 'alias') { return new AppendLabel(); }
        return ' AbC ';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function appendLabels(array $rows): array
{
    $out = 'start';
    $snapshots = [];
    foreach ($rows as $row) {
        $snapshots[] = ($out .= '<' . ($row['alias'] ?? 'none') . '>');
        $out .= "{$row['meta']['name']}\0{$row['id']}";
        $out .= trim($row['name']) . ':' . strtolower($row['name']);
        $out .= $row['meta']['name'];
        $out .= trim($row['name']);
        $out .= strtolower($row['name']);
        $out .= ltrim($row['name']) . '/' . rtrim($row['name']) . ';';
    }
    return [$out, $snapshots];
}

function main(): void
{
    $rows = [
        ['id' => PHP_INT_MIN, 'meta' => ['name' => "x\0y"], 'name' => "\0 A\0B ", 'alias' => null],
        ['id' => 0, 'meta' => ['name' => false], 'name' => '', 'alias' => 0],
        ['id' => -5, 'meta' => ['name' => ''], 'name' => 'xyz'],
    ];
    echo json_encode(appendLabels($rows)), "\n";
    echo json_encode(appendLabels([new AppendRow()])), "\n";
    $out = str_repeat(' a ', 4);
    $data = [['key' => $out]];
    foreach ($data as $row) {
        $out .= ($row['key'] ?? '') . '/';
        $out .= trim($row['key']) . '.';
    }
    echo json_encode([$out, $data]), "\n";
    foreach ([['name' => []]] as $row) {
        try {
            $out .= 'bad:' . trim($row['name']);
        } catch (TypeError $e) { echo 'caught ', $out, "\n"; }
    }
}
?>
--EXPECT--
["start<none>x\u0000y\u0000-9223372036854775808A\u0000B:\u0000 a\u0000b x\u0000yA\u0000B\u0000 a\u0000b A\u0000B \/\u0000 A\u0000B;<0>\u00000:\/;<none>\u0000-5xyz:xyzxyzxyzxyz\/xyz;",["start<none>","start<none>x\u0000y\u0000-9223372036854775808A\u0000B:\u0000 a\u0000b x\u0000yA\u0000B\u0000 a\u0000b A\u0000B \/\u0000 A\u0000B;<0>","start<none>x\u0000y\u0000-9223372036854775808A\u0000B:\u0000 a\u0000b x\u0000yA\u0000B\u0000 a\u0000b A\u0000B \/\u0000 A\u0000B;<0>\u00000:\/;<none>"]]
has(alias) get(alias) cast get(meta) get(id) get(name) get(name) get(meta) get(name) get(name) get(name) get(name) ["start<label> META \u0000 AbC AbC: abc  META AbC abc AbC \/ AbC;",["start<label>"]]
[" a  a  a  a  a  a  a  a \/a  a  a  a.",[{"key":" a  a  a  a "}]]
caught  a  a  a  a  a  a  a  a /a  a  a  a.
