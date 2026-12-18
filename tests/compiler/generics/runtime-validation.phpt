--TEST--
Std runtime initialization rejects invalid list structure, dimensions, keys, element types and Boxes
--FILE--
<?php
function check_vector($input): void
{
    try {
        std::vector<int>($input);
        echo "ok\n";
    } catch (TypeError $e) {
        echo "type\n";
    } catch (ValueError $e) {
        echo "shape\n";
    }
}

function check_maps(array $data): void
{
    try {
        std::map<int, int>($data);
        echo "int ";
    } catch (TypeError $e) { echo "- "; }
    try {
        std::orderedMap<int, int>($data);
        echo "int ";
    } catch (TypeError $e) { echo "- "; }
    try {
        std::map<string, int>($data);
        echo "str ";
    } catch (TypeError $e) { echo "- "; }
    try {
        std::orderedMap<string, int>($data);
        echo "str\n";
    } catch (TypeError $e) { echo "-\n"; }
}

function check_matrix($data): void
{
    try {
        std::array<int, [2, 2]>($data);
        echo "ok\n";
    } catch (ValueError $e) {
        echo "shape\n";
    } catch (TypeError $e) {
        echo "type\n";
    }
}

function main(): void
{
    $empty = [];
    $zero = std::array<int, 0>($empty);
    var_dump(count($zero));
    check_vector($empty);
    check_vector([1 => 7, 0 => 5]);
    check_vector([0 => 5, 2 => 7]);
    check_vector(['a' => 1]);
    check_vector([10, '20']);
    check_vector(5);
    check_vector(null);
    $wrong = std::vector<float>([1.5]);
    check_vector($wrong);
    $wrongMap = std::orderedMap<int, int>();
    check_vector($wrongMap);
    check_maps([]);
    check_maps([1, 2]);
    check_maps(['0' => 10]);
    check_maps(['01' => 10]);
    check_maps(['x' => 10, 0 => 20]);
    check_maps([-1 => 10, 7 => 20]);
    check_maps(['a' => 'not an int']);
    $sparse = [-1 => 8, 7 => 9];
    $m = std::map<int, int>($sparse);
    $o = std::orderedMap<int, int>($sparse);
    var_dump($m[-1], $o[7]);
    check_matrix([[1, 2], [3, 4]]);
    check_matrix([[1, 2], [3]]);
    check_matrix([[1, 2], [1 => 3, 0 => 4]]);
    check_matrix([[1, 2], [3, '4']]);
    check_matrix([[1, 2], 3]);
    $shape = std::array<int, [1, 4]>();
    check_matrix($shape);
}
?>
--EXPECT--
int(0)
ok
shape
shape
shape
type
type
type
type
type
int int - -
int int - -
int int - -
- - str str
- - - -
int int - -
- - - -
int(8)
int(9)
ok
shape
shape
type
type
type
