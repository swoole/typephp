--TEST--
Guarded mutation preserves shared arrays, aliases, foreach targets and nullsafe dispatch
--FILE--
<?php
class CollectionLeaf {
    public int $n = 0;
    public function read(): int { return $this->n; }
}
class CollectionBranch {
    public array $items = ['a' => 3, 1 => 4];
    public ?CollectionLeaf $leaf = null;
}
class CollectionRoot {
    public ?CollectionBranch $branch = null;
    public array $items = ['x' => -10, 'y' => '2', 'z' => 2];
    public int $n = 2;
    public string $label = 'item';
}
function main(): void {
    $o = new CollectionRoot();
    $sum = 0;
    $nested = ['a' => [1 => false], 'b' => [1 => null]];
    $hits = 0;
    $o->branch = new CollectionBranch();
    $snapshot = $o->branch->items;
    $other = ['z' => 11, 9 => 8];
    for ($i = 0; $i < 3; ++$i) {
        $key = ($i & 1) ? 'a' : '1';
        $row = ($i & 1) ? 'a' : 'b';
        $field = '1';
        $nested[$row][$field] ??= ++$hits;
        $o->branch->items[$key] = $i & 7;
        unset($o->branch->items[$key]);
        $sum += $o?->branch?->leaf?->read() ?? 100;
        $o->branch->leaf = new CollectionLeaf();
        $o->branch->leaf->n = $i & 7;
        $merged = array_merge($o->items, $other);
        echo sprintf('%s:%d', $o->label, $o->n), ' ', array_search($i, $o->items, true) === false ? '-' : 'yes',
            ' ', strlen(implode('::', $o->items)), ' ', json_encode($merged), "\n";
    }
    echo json_encode([$snapshot, $o->branch->items, $nested, $hits, $sum]), "\n";
    $list = [2, 3, 4, 6];
    $saved = $list;
    for ($i = 0; $i < 2; ++$i) {
        $map = array_map(function (int $v) use ($o): int { return $v + $o->n; }, $list);
        $keep = array_filter($list, function (int $v) use ($o): bool { return $v > $o->n; });
        $o->n = 3;
        echo json_encode([$map, $keep]), "\n";
        $list = ['x' => 2, 4 => 5];
    }
    $list = $saved;
    foreach ($list as $k => $v) {
        if (($v & 1) === 0) { unset($list[$k]); }
    }
    echo json_encode([$list, $k, $v, $saved]), "\n";
    $list = ['a' => 2, 'b' => 1, 'c' => 4];
    for ($i = 0; $i < 1; ++$i) {
        foreach ($list as $k => $v) {
            if (($v & 1) === 0) { unset($list[$k]); }
        }
    }
    echo json_encode([$list, $k, $v]), "\n";
    $plain = $saved;
    for ($i = 0; $i < 3; ++$i) {
        foreach ($plain as &$ref) { $ref = ($ref + ($i & 3)) & 7; }
        unset($ref);
        $j = 0;
        while ($j < count($plain)) { $sum += $plain[$j]; ++$j; }
    }
    $alias = &$plain[1];
    for ($i = 0; $i < 2; ++$i) {
        foreach ($plain as &$ref) { $ref = ($ref + 2) & 7; }
        unset($ref);
    }
    echo json_encode([$alias, $plain, $saved, $sum]), "\n";
}
?>
--EXPECT--
item:2 - 9 {"x":-10,"y":"2","z":11,"0":8}
item:2 - 9 {"x":-10,"y":"2","z":11,"0":8}
item:2 yes 9 {"x":-10,"y":"2","z":11,"0":8}
[{"a":3,"1":4},[],{"a":{"1":false},"b":{"1":1}},1,101]
[[4,5,6,8],{"1":3,"2":4,"3":6}]
[{"x":5,"4":8},{"4":5}]
[{"1":3},3,6,[2,3,4,6]]
[{"b":1},"c",4]
[2,[1,2,3,5],[2,3,4,6],154]
