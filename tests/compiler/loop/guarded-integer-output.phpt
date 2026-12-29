--TEST--
Foreach indexing and grouping preserve duplicate keys, final bindings and fallback order
--FILE--
<?php
class IndexedEntry {
    public array $data = ['a' => 2];
}
class OtherEntry {
    public int $prefix = 5;
    public array $data = ['b' => 7];
}
function indexValues(array $input, array $seed): void {
    $index = $seed;
    $seen = $seed;
    $groups = [];
    foreach ($input as $key => $v) {
        $index[$v] = $key;
    }
    foreach ($input as $v) {
        if (!isset($seen[$v])) {
            $seen[$v] = 1;
        }
    }
    foreach ($input as $v) {
        $groups[$v & 3][] = $v;
    }
    echo json_encode([$index, $seen, $groups, $key, $v, $seed]), "\n";
}
function main(): void {
    indexValues([4, 2, 4, -2], []);
    indexValues([4, 2, 4, 3], [4 => 7, 3 => null]);
    indexValues([1 => 3, 3 => 7, 8 => 3], []);
    $shared = [2];
    indexValues([3, &$shared[0], 7], []);
    $objects = [new IndexedEntry(), new OtherEntry(), new IndexedEntry()];
    $old = $objects[0]->data;
    $sum = 0;
    $a = [1, 2, 3, 4];
    $table = ['x' => 10, 'y' => 20];
    $keys = ['x', 'z'];
    for ($i = 0; $i < 4; $i++) {
        $k = ($i & 1) ? 'a' : 'b';
        $objects[0]->data['a'] = $i & 7;
        foreach ($objects as $obj) {
            $sum += $obj->data[$k] ?? 3;
        }
        $p = $i & 3;
        $a[(string)$p] = $i & 7;
        $sum += $a[$p] ?? $a[(string)$p] ?? 0;
        $sum += $a[$p] & 3;
        $sum += $table[$keys[$i & 1]] ?? -1;
        $b = array_replace($a, [$i & 3 => $i & 1]);
        $labels = array_map(function (string $name): string { return 'k' . $name; }, array_keys($table));
        $tags = array_map(fn(string $name): string => $name . '!', array_keys($table));
    }
    echo json_encode([$sum, $old, $obj->data, $a, $b, $labels, $tags]), "\n";
}
?>
--EXPECT--
[{"4":2,"2":1,"-2":3},{"4":1,"2":1,"-2":1},{"0":[4,4],"2":[2,-2]},3,-2,[]]
[{"4":2,"3":3,"2":1},{"4":7,"3":1,"2":1},{"0":[4,4],"2":[2],"3":[3]},3,3,{"4":7,"3":null}]
[{"3":8,"7":3},{"3":1,"7":1},{"3":[3,7,3]},8,3,[]]
[{"3":0,"2":1,"7":2},{"3":1,"2":1,"7":1},{"3":[3,7],"2":[2]},2,7,[]]
[70,{"a":2},{"a":2},[0,1,2,3],[0,1,2,1],["kx","ky"],["x!","y!"]]
