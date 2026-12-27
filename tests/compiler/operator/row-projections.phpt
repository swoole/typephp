--TEST--
Array projections capture nested fields, optional values and transformed strings in source order
--FILE--
<?php
declare(strict_types=1);

final class ProjectionRow implements ArrayAccess
{
    public int $id = 3;
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        ++$this->id;
        return $key !== 'missing';
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'id') { return $this->id; }
        ++$this->id;
        if ($key === 'meta') { return ['name' => ' ABC ']; }
        return ' X ';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function projectRows(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = [$row['id'], $row['meta']['name'], $row['alias'] ?? 'none', $row['id']];
        $out[] = ['name' => trim($row['meta']['name']), 'id' => $row['id'],
            'alias' => strtolower($row['alias'] ?? 'N/A'), 'missing' => $row['missing'] ?? 42];
        $out[] = [$row['alias'] ?? null, $row['missing'] ?? false, $row['meta']['name']];
    }
    return $out;
}

function projectReferences(mixed $name, mixed $id): void
{
    $rows = [
        ['id' => &$id, 'meta' => ['name' => &$name], 'alias' => '0'],
        ['id' => 2, 'meta' => ['name' => ''], 'alias' => null],
        ['id' => 4, 'meta' => ['name' => 'xyz']],
    ];
    $result = projectRows($rows);
    $name = 'changed';
    $id = 23;
    echo json_encode($result), "\n";
}

function packedCopies(array $rows): array
{
    $out = [];
    foreach ($rows as $table) {
        $out[] = [$table['id'], $table['meta']['name'], $table['alias'] ?? 'none'];
    }
    return $out;
}

function main(): void
{
    projectReferences(" \tA\0B  ", 11);
    echo json_encode(projectRows([new ProjectionRow()])), "\n";
    $input = [['id' => ['id' => 2], 'meta' => ['name' => ['data']], 'alias' => [3]]];
    $copy = packedCopies($input);
    $copy[0][1][] = 'new';
    echo json_encode([$copy, $input]), "\n";
    $out = [];
    foreach ([['name' => [], 'meta' => ['name' => 'x']]] as $row) {
        try {
            $out[] = [$row['meta']['name'], trim($row['name']), $row['never']];
        } catch (TypeError $e) { echo "type error\n"; }
    }
    echo count($out), "\n";
}
?>
--EXPECT--
[[11," \tA\u0000B  ","0",11],{"name":"A\u0000B","id":11,"alias":"0","missing":42},["0",false," \tA\u0000B  "],[2,"","none",2],{"name":"","id":2,"alias":"n\/a","missing":42},[null,false,""],[4,"xyz","none",4],{"name":"xyz","id":4,"alias":"n\/a","missing":42},[null,false,"xyz"]]
get(id) get(meta) has(alias) get(alias) get(id) get(meta) get(id) has(alias) get(alias) has(missing) has(alias) get(alias) has(missing) get(meta) [[3," ABC "," X ",6],{"name":"ABC","id":7,"alias":" x ","missing":42},[" X ",false," ABC "]]
[[[{"id":2},["data","new"],[3]]],[{"id":{"id":2},"meta":{"name":["data"]},"alias":[3]}]]
type error
0
