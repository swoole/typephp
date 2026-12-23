--TEST--
Integer accumulation short-circuits coalescing reads and falls back before observable offsets
--FILE--
<?php
class CoalesceOffsets implements ArrayAccess {
    public function offsetExists(mixed $key): bool { echo "exists\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get\n"; return 8; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}
function accumulate_chain(array $a, array $b): void {
    $sum = 10;
    $sum += $a['x'] ?? $b[1]['y'] ?? $a['z'] ?? 7;
    echo $sum, "\n";
}
function main(): void {
    $b = [1 => new CoalesceOffsets()];
    accumulate_chain(['x' => 0], $b);
    accumulate_chain(['x' => false], $b);
    accumulate_chain(['x' => '23'], $b);
    accumulate_chain(['x' => null], $b);
    accumulate_chain([], [1 => ['y' => -3]]);
    accumulate_chain(['z' => 4], []);
    accumulate_chain([], []);
    $value = std::any(1);
    $row = ['x' => &$value];
    accumulate_chain($row, []);
    $value = 9;
    accumulate_chain($row, []);
}
?>
--EXPECT--
10
10
33
exists
get
18
7
14
17
11
19
