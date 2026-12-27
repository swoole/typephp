--TEST--
Row formats respect positional conversions, binary data and overloaded field evaluation
--FILE--
<?php
declare(strict_types=1);

final class FormatLabel
{
    public function __toString(): string
    {
        echo "cast ";
        return 'label';
    }
}

final class FormatRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return false;
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'id') { return -7; }
        if ($key === 'meta') { return ['name' => 'nested']; }
        return new FormatLabel();
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function formatRows(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = "item:{$row['meta']['name']}\0{$row['id']}";
        $out[] = sprintf('%2$s/%1$05d/%%/%2$s', $row['id'], $row['name']);
        $out[] = sprintf('%s:%s', $row['alias'] ?? 'none', $row['meta']['name']);
    }
    return $out;
}

function main(): void
{
    $rows = [
        ['id' => -24, 'meta' => ['name' => 4], 'name' => "a\0b", 'alias' => 0],
        ['id' => PHP_INT_MIN, 'meta' => ['name' => 'x'], 'name' => '', 'alias' => null],
        ['id' => '18', 'meta' => ['name' => null], 'name' => new FormatLabel()],
        ['id' => 1.5, 'meta' => ['name' => false], 'name' => true],
    ];
    echo json_encode(formatRows($rows)), "\n";
    echo json_encode(formatRows([new FormatRow()])), "\n";
}
?>
--EXPECT--
cast cast ["item:4\u0000-24","a\u0000b\/-0024\/%\/a\u0000b","0:4","item:x\u0000-9223372036854775808","\/-9223372036854775808\/%\/","none:x","item:\u000018","label\/00018\/%\/label","none:","item:\u00001.5","1\/00001\/%\/1","none:"]
get(meta) get(id) get(id) get(name) cast cast has(alias) get(meta) ["item:nested\u0000-7","label\/-0007\/%\/label","none:nested"]
