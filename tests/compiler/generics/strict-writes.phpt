--TEST--
Exact generic writes and keys, with integer to float widening and no partial updates
--FILE--
<?php
class Defaults {
    public std::list<float> $values = [1];
}
function dynamicValue(mixed $v): mixed { return $v; }
function main(): void {
    $v = std::vector<int>([4]);
    $m = std::orderedMap<string, int>();
    $a = std::array<int, 2>();
    try { $v[] = dynamicValue("2"); } catch (TypeError $e) { echo "append\n"; }
    try { $m[dynamicValue(3)] = 1; } catch (TypeError $e) { echo "key\n"; }
    try { $a[0] = dynamicValue(2.1); } catch (TypeError $e) { echo "fixed\n"; }
    try { $m["x"] += dynamicValue(false); } catch (TypeError $e) { echo "compound\n"; }
    try { var_dump(isset($m[dynamicValue(2)])); } catch (TypeError $e) { echo "isset\n"; }
    try { unset($v[dynamicValue("0")]); } catch (TypeError $e) { echo "unset\n"; }
    try { var_dump($a[dynamicValue(false)]); } catch (TypeError $e) { echo "index\n"; }
    var_dump(count($v), $v[0], count($m), $a[0]);
    $src = [2, 3.5];
    $points = std::vector<float>($src);
    $points[] = dynamicValue(3);
    $fixed = std::array<float, 1>([4]);
    $list = std::list<float>([5]);
    $list[] = 6;
    $list[] = dynamicValue(7);
    $dict = std::dict<int, float>($src);
    $defaults = new Defaults();
    var_dump($points[0], $points[2], $fixed[0], $list[0], $list[1], $list[2], $dict[0], $src[0], $defaults->values[0]);
}
?>
--EXPECT--
append
key
fixed
compound
isset
unset
index
int(1)
int(4)
int(0)
int(0)
float(2)
float(3)
float(4)
float(5)
float(6)
float(7)
float(2)
int(2)
float(1)
