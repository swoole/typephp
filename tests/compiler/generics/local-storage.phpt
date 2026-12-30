--TEST--
Local scalar Std containers preserve initialization, iteration, array validation and Box sharing
--FILE--
<?php
function localValues(array $numbers, array $labels): void {
    $v = std::vector<int>($numbers);
    $grid = std::array<int, 64>();
    $tree = std::orderedMap<string, int>($labels);
    $map = std::map<int, string>(['left', 'right']);
    $sized = std::vector<float>(3);
    $v->push(9);
    $grid[63] = $v->pop();
    $tree['total'] = $v[0] + $v[1] + $grid[63];
    foreach ($tree as $key => $val) {
        echo $key, '=', $val, "\n";
    }
    echo $map[1], ' ', count($map), ' ', $grid[1], ' ', $sized[2], "\n";
    $v->clear();
    var_dump(isset($v), empty($v), $v->isEmpty());
}

function gridValue(array $source): int {
    $grid = std::array<int, [2, 2]>($source);
    return $grid[1][0];
}

function firstName(array $source): string {
    $names = std::vector<string>($source);
    return $names[0];
}

function orderedSize(array $source): int {
    $tree = std::orderedMap<string, int>($source);
    return count($tree);
}

function share(std::vector<int> $values): std::vector<int> {
    $values[0] = 5;
    return $values;
}

function main(): void {
    localValues([2, 4], ['z' => 8, 'a' => 1]);
    echo gridValue([[1, 2], [3, 4]]), "\n";
    try { gridValue([[1, 2], [3]]); } catch (ValueError $e) { echo "shape\n"; }
    try { firstName(['alice', 2]); } catch (TypeError $e) { echo "element\n"; }
    try { firstName([1 => 'alice']); } catch (ValueError $e) { echo "list\n"; }
    try { orderedSize(['a' => 1, 2 => 2]); } catch (TypeError $e) { echo "key\n"; }
    $v = std::vector<int>([1]);
    $alias = share($v);
    $alias[] = 7;
    echo $v[0], ' ', $v[1], "\n";
    $tree = std::orderedMap<string, int>(['x' => 3]);
    $boxes = [$tree];
    $same = $boxes[0]->toStdOrderedMap<string, int>();
    $same['x'] = 4;
    echo $tree['x'], "\n";
}
?>
--EXPECT--
a=1
total=15
z=8
right 2 0 0
bool(true)
bool(true)
bool(true)
3
shape
element
list
key
5 7
4
