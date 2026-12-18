--TEST--
Std runtime constructors retain Zend object identity, detach references and validate each stored element type
--FILE--
<?php
class Entry {
    public int $id = 1;
}
class ChildEntry extends Entry {}
class OtherEntry {}

function from_objects(array $entries): std::vector<Entry>
{
    return std::vector<Entry>($entries);
}

function main(): void
{
    $entries = [new ChildEntry()];
    $v = from_objects($entries);
    $c = std::vector<Entry>($v);
    $item = $c[0];
    $item->id = 11;
    var_dump($v[0]->id);
    $c[0] = new Entry();
    var_dump($v[0]->id, $c[0]->id);
    try {
        from_objects([new Entry(), new OtherEntry()]);
    } catch (TypeError $e) { echo "wrong class\n"; }
    $flags = [true, false];
    $bits = std::vector<bool>($flags);
    var_dump($bits[0], $bits[1]);
    $x = std::any(20);
    $data = [&$x, 21];
    $ints = std::vector<int>($data);
    $any = std::array<any, 2>($data);
    $x = 30;
    var_dump($ints[0], $any[0], $data[0]);
    $arrays = [['k' => 1]];
    $fixed = std::array<array, 1>($arrays);
    $leaf = $fixed[0];
    var_dump($leaf['k']);
    $floats = [1.5, 2.5];
    $points = std::vector<float>($floats);
    var_dump($points[0]);
    try {
        $textsForFloat = ["1.5"];
        std::vector<float>($textsForFloat);
    } catch (TypeError $e) { echo "wrong float\n"; }
    $texts = ['hello', 'world'];
    $names = std::vector<string>($texts);
    var_dump($names[1]);
    $nums = [std::bigInt(123)];
    $big = std::vector<bigint>($nums);
    var_dump($big[0]->toString());
    try {
        std::vector<decimal>($nums);
    } catch (TypeError $e) { echo "wrong numeric type\n"; }
}
?>
--EXPECT--
int(11)
int(11)
int(1)
wrong class
bool(true)
bool(false)
int(20)
int(20)
int(30)
int(1)
float(1.5)
wrong float
string(5) "world"
string(3) "123"
wrong numeric type
