--TEST--
Read returned containers once and keep the selected Box alive
--FILE--
<?php
function items(): std::vector<int> {
    echo "items\n";
    return std::vector<int>([11, 12]);
}
function grid(): std::array<int, [2, 2]> {
    echo "grid\n";
    return std::array<int, [2, 2]>([[1, 2], [3, 4]]);
}
function select_items(bool $ok, std::vector<int> $a, std::vector<int> $b): std::vector<int> {
    return $ok ? $a : $b;
}
function main(): void {
    var_dump(items()[0], count(items()));
    foreach (items() as $item) {
        var_dump($item);
    }
    var_dump(grid()[1][0], count(grid()[0]));
    $a = std::vector<int>([1]);
    $b = std::vector<int>([2]);
    $v = select_items(false, $a, $b);
    $v[0] = 9;
    var_dump($a[0], $b[0]);
    $n = match (count($v)) { 1 => $v, default => items() };
    var_dump($n[0]);
    var_dump(std::vector<bool>([true])[0]);
}
?>
--EXPECT--
items
items
int(11)
int(2)
items
int(11)
int(12)
grid
grid
int(3)
int(2)
int(1)
int(9)
int(9)
bool(true)
