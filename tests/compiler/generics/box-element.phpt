--TEST--
Box recovery from an array element snapshots the owner at the conversion site
--FILE--
<?php
function change(array $boxes): void
{
    $matrix = $boxes['matrix']->toStdArray(Type::Int, [2, 3]);
    $map = $boxes['map']->toStdMap(Type::Str, Type::Int);
    $ordered = $boxes['ordered']->toStdOrderedMap(Type::Int, Type::Str);
    $items = $boxes['items']->toStdVector(Type::Int);
    $boxes['items'] = null;
    $matrix[1][2] = 7;
    $map['key'] = 8;
    $ordered[9] = 'nine';
    $items[] = 42;
}

function main(): void
{
    $values = std::vector<int>([1]);
    $matrix = std::array<int, [2, 3]>();
    $map = std::map<string, int>();
    $ordered = std::orderedMap<int, string>();
    $boxes = ['items' => $values, 'matrix' => $matrix, 'map' => $map, 'ordered' => $ordered];
    change($boxes);
    var_dump($matrix[1][2], $map['key'], $ordered[9], $values[1]);
}
?>
--EXPECT--
int(7)
int(8)
string(4) "nine"
int(42)
