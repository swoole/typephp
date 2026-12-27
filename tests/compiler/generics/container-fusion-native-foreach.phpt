--TEST--
Native foreach preserves identity, eager callback checks, read boundaries and mutation snapshots
--FILE--
<?php
#[Native]
class Row {
    public uint8 $id;
    public float32 $score;
    public function __construct(int $id) {
        $this->id = $id;
        $this->score = 16777216.0;
    }
}

#[Native]
function makeRows(): std::vector<Row> {
    $rows = std::vector<Row>();
    $rows->push(new Row(7));
    $rows->push(new Row(9));
    return $rows;
}

#[Native]
function firstMatch(std::vector<Row> $rows, Row $selected): int {
    foreach ($rows->filter(fn(Row $r): bool => $r->id > 0)->map(fn(Row $r): Row => $r) as $i => $row) {
        if ($row !== $selected) {
            continue;
        }
        return $i * 100 + $row->id;
    }
    return -1;
}

function main(): void {
    $a = new Row(100);
    $b = new Row(200);
    $v = std::vector<Row>();
    $v->push($a);
    $v->push($b);
    $v->push($a);
    var_dump(firstMatch($v, $b), firstMatch($v, new Row(100)));
    $offset = -2;
    $sum = 0;
    foreach ($v->filter(fn(Row $r): bool => $r->id >= 100)->slice($offset, 2) as $i => $row) {
        $sum += $i + $row->id;
    }
    var_dump($sum, $row === $a);
    $sum = 0;
    foreach ($v->map(fn(Row $r): uint8 => $r->id * 10)->slice(1) as $n) {
        $sum += $n;
    }
    $score = 0.0;
    foreach ($v->map(fn(Row $r): float32 => $r->score + 1.0) as $x) {
        $score += $x;
    }
    var_dump($sum, $score === 50331648.0);

    $tree = std::orderedMap<uint16, Row>();
    $tree[500] = $b;
    $tree[2] = $a;
    $total = 0;
    foreach ($tree->filter(fn(Row $r): bool => $r->id > 0) as $key => $value) {
        $total += $key + $value->id;
    }
    var_dump($total, $value === $b);
    $map = std::map<string, Row>();
    $map['a'] = $a;
    $map['b'] = $b;
    $seen = 0;
    foreach ($map->values()->filter(fn(Row $r): bool => $r === $a) as $pos => $entry) {
        $seen += $entry->id + $pos;
    }
    var_dump($seen, $entry === $a);

    $slots = std::array<Row, 3>();
    $slots[1] = $a;
    $hits = 0;
    foreach ($slots->slice(1, 1)->filter(fn(Row $r): bool => true) as $one) {
        $hits += $one->id;
    }
    $slots[0] = $b;
    $key = 99;
    $last = $a;
    try {
        foreach ($slots->filter(fn(Row $r): bool => true) as $key => $last) {
            ++$hits;
            break;
        }
    } catch (Error $e) {
        echo "checked before binding\n";
    }
    try {
        foreach ($slots->map(fn(Row $r): int => $r->id)->slice(0, 1) as $id) {
            ++$hits;
        }
    } catch (Error $e) {
        echo "checked before slice\n";
    }
    try {
        foreach ($slots->filter(fn(Row $r): bool => true)->slice(0, 0) as $empty) {
            ++$hits;
        }
    } catch (Error $e) {
        echo "checked before empty window\n";
    }
    var_dump($hits, $key, $last === $a);

    // Mutating the first occurrence must not cause the second to be filtered out.
    foreach ($v->filter(fn(Row $r): bool => $r->id === 100) as $item) {
        ++$item->id;
    }
    var_dump($a->id);
    foreach (makeRows()->filter(fn(Row $r): bool => $r->id > 0) as $saved) {
        break;
    }
    for ($i = 0; $i < 100000; ++$i) {
        $discard = new Row($i);
    }
    var_dump($saved->id);
}
?>
--EXPECT--
int(300)
int(-1)
int(301)
bool(true)
int(440)
bool(true)
int(802)
bool(true)
int(100)
bool(true)
checked before binding
checked before slice
checked before empty window
int(100)
int(99)
bool(true)
int(102)
int(7)
