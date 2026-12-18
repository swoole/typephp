--TEST--
Generic Std factories share typed storage and preserve fixed shapes, lengths and PHP array references
--FILE--
<?php
function fill(std::array<int, [3, 4]> $matrix): void
{
    $matrix[2][3] = 42;
}

function read_cell(std::array<int, [3, 4]> $matrix): int
{
    return $matrix[2][3];
}

function append_id(std::list<int> &$ids): void
{
    $ids[] = 99;
}

function dynamic_input($value) { return $value; }

function main(): void
{
    $a = std::array<int, [3, 4]>();
    $b = std::array<int, [3, 4]>([[1, 2, 3, 4], [5, 6, 7, 8], [9, 10, 11, 12]]);
    fill($a);
    fill($b);
    var_dump(read_cell($a), read_cell($b));
    $wrong = std::array<int, [4, 3]>();
    try {
        fill(dynamic_input($wrong));
    } catch (TypeError $e) {
        echo "wrong shape\n";
    }

    $grid = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $v = std::vector<int>([1, 2, 3]);
    $sized = std::vector<float>(8);
    $map = std::map<string, int>(['a' => 7]);
    $ordered = std::orderedMap<int, string>([]);
    $ordered[2] = 'hi';
    $ids = std::list<int>([5, 6]);
    $copy = $ids;
    append_id($ids);
    $dict = std::dict<string, int>(['a' => 123]);
    var_dump($grid[1][1], count($sized), $v[2], $map['a'], $ordered[2], count($copy), $ids[2], $dict['a']);
}
?>
--EXPECT--
int(42)
int(42)
wrong shape
int(4)
int(8)
int(3)
int(7)
string(2) "hi"
int(2)
int(99)
int(123)
