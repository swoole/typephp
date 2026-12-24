--TEST--
Integer reductions and strict key selection preserve order, references, overflow and fallback calls
--FILE--
<?php
function foldValues(array $items, int $initial, int $bias): mixed {
    return array_reduce($items, fn($carry, $value) => $carry + $value + ($bias & 1), $initial);
}
function matchingKeys(array $items, int $target): array {
    return array_keys($items, $target, true);
}
function main(): void {
    $v = std::any(4);
    $mixed = ['s' => '4', -1 => 4, 6 => &$v, '04' => 4, 9 => 4.0, 'b' => true];
    echo json_encode(matchingKeys($mixed, 4)), "\n";
    $v = 9;
    echo json_encode(matchingKeys($mixed, 4)), "\n";
    echo json_encode(matchingKeys([1, 2, 1, 1], 1)), "\n";
    echo json_encode(matchingKeys([1, 2, 3], 0)), "\n";
    var_dump(foldValues([], 7, 1), foldValues([2, 3, 4], 1, 3));
    var_dump(foldValues(['a' => 1, 8 => 5], 3, 0));
    var_dump(foldValues([2, '3', &$v], 1, 1));
    var_dump(is_float(foldValues([1, 2], PHP_INT_MAX, 0)));
    $values = [4, 5, 6];
    var_dump(array_reduce($values, fn($a, $b) => $a - $b, 1));
    $calls = std::any(0);
    $sum = array_reduce($values, function ($a, $b) use (&$calls) {
        ++$calls;
        return $a + $b;
    }, 0);
    var_dump($sum, $calls);
}
?>
--EXPECT--
[-1,6,"04"]
[-1,"04"]
[0,2,3]
[]
int(7)
int(13)
int(9)
int(18)
bool(true)
int(-14)
int(15)
int(3)
