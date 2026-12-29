--TEST--
Nested writes and unsets respect numeric keys, shared rows and late offsets
--FILE--
<?php
class LookupChild {
    public array $values = ['x' => 4, 1 => 3, '01' => 7];
    public function put(string $key, int $value): void {
        $this->values[$key] = $value;
    }
    public function get(string $key): int {
        return $this->values[$key] ?? 5;
    }
}
class LookupParent {
    public ?LookupChild $child = null;
    public array $rows = ['r' => ['01' => 10, 1 => 2]];
}
function adjust(array &$items, string $key, int $step): void {
    $items[$key] = ($items[$key] ?? 1) + $step;
}
function main(): void {
    $owner = new LookupParent();
    $backup = new LookupParent();
    $saved = $owner->rows;
    $counts = ['1' => 7, '01' => null];
    $copy = $counts;
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $key = ($i & 1) ? '1' : '01';
        $sum += $owner->child->values[$key] ?? 9;
        $owner->rows['r'][$key] = $i;
        $sum += (int)$owner->rows['r'][$key];
        unset($owner->rows['r'][$key]);
        adjust($counts, $key, 2);
        $child = new LookupChild();
        $child->put($key, $i);
        $sum += $child->get($key);
        $owner->child = $child;
        $all = array_values($child->values);
        echo json_encode($all), "\n";
    }
    echo json_encode([$sum, $counts, $copy, $owner->rows, $backup->rows, $saved]), "\n";
    $row = [1, 2, 3];
    $rows = [$row, $row];
    $old = $rows;
    for ($i = 0; $i < 3; ++$i) {
        $r = $i & 1;
        $c = $i;
        $rows[$r][$c] = $i;
        unset($rows[$r][$c]);
    }
    echo json_encode([$old, $row, $rows]), "\n";
    $check = new LookupChild();
    $check->values['null'] = null;
    echo $check->get('missing'), ' ', $check->get('null'), "\n";
    $check->values['wrong'] = 'text';
    try {
        echo $check->get('wrong');
    } catch (TypeError $e) {
        echo "invalid return\n";
    }
    $n = std::any(3);
    $check->values['alias'] = &$n;
    $check->put('alias', 8);
    echo $n, ' ', $check->get('alias'), "\n";
}
?>
--EXPECT--
[4,3,0]
[4,1,7]
[4,3,2]
[4,3,7]
[34,{"1":11,"01":5},{"1":7,"01":null},{"r":[]},{"r":{"01":10,"1":2}},{"r":{"01":10,"1":2}}]
[[[1,2,3],[1,2,3]],[1,2,3],[{"1":2},{"0":1,"2":3}]]
5 5
invalid return
8 8
