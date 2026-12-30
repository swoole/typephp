--TEST--
Property array consumers preserve keys, conversions, collisions and coalesced fallbacks
--FILE--
<?php
class DataRows {
    public array $data = ['a' => 1, 'b' => 2, 'c' => 2, 'd' => 0];
    public array $objects = [];
    public int $n = 3;
}
function doubleValue(int $x): int {
    return $x * 2;
}
function main(): void {
    $o = new DataRows();
    $o->objects = [$o, new DataRows()];
    $other = ['b' => null, 'a' => 2];
    $total = 0;
    for ($i = 0; $i < 4; $i++) {
        $total += count(array_diff($o->data ?? [], $other));
        $total += count(array_intersect_key($o->data ?? [], $other));
        $total += count(array_unique($o->data ?? []));
        $total += count(array_filter($o->data ?? []));
        $total += array_sum(array_column($o->objects, 'n'));
        $u = array_unique($o->data ?? []);
        $d = array_diff($o->data ?? [], $other);
        $p = array_intersect_key($o->data ?? [], $other);
        try {
            $r = array_map('doubleValue', $o->data ?? []);
        } catch (TypeError $e) {
            $r = ['invalid'];
        }
        echo json_encode([$u, $d, $p, $r, $total]), "\n";
        if ($i === 0) {
            $o->data = [7 => 'invalid', 'a' => 2, 'b' => 34];
            $o->objects = [['n' => 7], ['n' => 1]];
        } elseif ($i === 1) {
            $o->data = [1, 33, 65, 97, 1];
        } else {
            $o->data = [];
        }
    }
}
?>
--EXPECT--
[{"a":1,"b":2,"d":0},{"a":1,"d":0},{"a":1,"b":2},{"a":2,"b":4,"c":4,"d":0},16]
[{"7":"invalid","a":2,"b":34},{"7":"invalid","b":34},{"a":2,"b":34},["invalid"],34]
[[1,33,65,97],[1,33,65,97,1],[],[2,66,130,194,2],56]
[[],[],[],[],64]
