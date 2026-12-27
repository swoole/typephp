--TEST--
Fused Native pipelines track object variables at storage time, preserving aliases and null errors
--FILE--
<?php
#[Native]
class Row {
    public uint16 $id = 0;
}

#[Native]
function useParameter(Row $seed): void {
    $rows = std::array<Row, 2>();
    $seed->id = 7;
    $rows->fill($seed);
    $copy = $seed;
    $seed = null;
    $first = $rows->filter(fn(Row $r): bool => $r->id === 7)->first();
    var_dump($first === $copy);
    $copy->id = 9;
    var_dump($rows->map(fn(Row $r): int => $r->id)->last());

    $duplicate = clone $copy;
    $index = std::map<int, Row>();
    $index[$copy->id] = $copy;
    var_dump($index->filter(fn(Row $r): bool => $r->id === 9)->keyExists(9));
    $ordered = std::orderedMap<int, Row>();
    $ordered->insert(1, $duplicate);
    $copy->id = 11;
    $saved = $ordered->values()->filter(fn(Row $r): bool => true)[0];
    var_dump($saved === $copy, $saved->id);
    $literal = std::vector<Row>([$copy, $duplicate]);
    var_dump($literal->filter(fn(Row $r): bool => $r->id > 10)->first() === $copy);
}

function checkNullable(?Row $item): void {
    $rows = std::vector<Row>();
    $rows->push(new Row());
    $rows[] = $item;
    try {
        var_dump(count($rows->filter(fn(Row $r): bool => true)) > 0);
    } catch (Error $e) { echo "nullable\n"; }
}

function rebind(Row $arg, bool $clear): void {
    $rows = std::vector<Row>();
    $rows->push(new Row());
    if ($clear) { $arg = null; }
    $rows->push($arg);
    try {
        var_dump($rows->map(fn(Row $r): int => $r->id)->first());
    } catch (Error $e) { echo "rebound\n"; }
}

function main(): void {
    $ids = std::vector<int>([1, 65538, 3, 4]);
    $rows = std::vector<Row>();
    foreach ($ids as $id) {
        $row = new Row();
        $row->id = $id;
        $rows->push($row);
    }
    $hit = $rows->filter(fn(Row $r): bool => $r->id >= 2)->first();
    var_dump($hit->id);
    $hit->id = 8;
    var_dump($rows->filter(fn(Row $r): bool => $r->id > 3)->count() >= 2);
    $sum = 0;
    foreach ($rows->filter(fn(Row $r): bool => $r->id < 5) as $part) {
        $sum += $part->id;
    }
    var_dump($sum, $rows[1] === $hit);
    $object = new Row();
    useParameter($object);
    var_dump($object->id);
    checkNullable(null);
    checkNullable($object);
    rebind($object, true);
    rebind($object, false);

    $loop = std::vector<Row>();
    $candidate = new Row();
    for ($i = 0; $i < 2; ++$i) {
        $loop->push($candidate);
        $candidate = null;
    }
    try {
        var_dump($loop->filter(fn(Row $r): bool => true)->first()->id);
    } catch (Error $e) { echo "loop back edge\n"; }
}
?>
--EXPECT--
int(2)
bool(true)
int(8)
bool(true)
bool(true)
int(9)
bool(true)
bool(false)
int(9)
bool(true)
int(11)
nullable
bool(true)
rebound
int(0)
loop back edge
