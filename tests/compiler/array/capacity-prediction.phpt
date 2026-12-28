--TEST--
Predicted append capacities preserve empty values, copies, references and mixed literal evaluation
--FILE--
<?php
function capacityForValues(int $size): array {
    $out = [];
    for ($i = 0; $i < $size; ++$i) { $out[] = $i * 3 + 1; }
    return $out;
}
function capacityNonzeroStart(): array {
    $out = [];
    for ($i = 1; $i < 4; ++$i) { $out[] = $i; }
    return $out;
}
function capacityForeachValues(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = (int)$value + 1; }
    return $out;
}
function capacityConstantValues(): array {
    $out = [];
    for ($i = 0; $i < 64; ++$i) { $out[] = $i; }
    return $out;
}
function capacityFilteredValues(array $input): array {
    $out = [];
    foreach ($input as $value) { if ($value > 0) { $out[] = $value; } }
    return $out;
}
function capacityCopyValues(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = $value; }
    return $out;
}
function capacityMapValue(int $value): int {
    global $capacitySource;
    $capacitySource[] = 99;
    return $value + 1;
}
function capacityMapValues(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = capacityMapValue((int)$value); }
    return $out;
}
function capacityRepeatedMixed(int $size): array {
    $out = [];
    for ($i = 0; $i < $size; ++$i) {
        $out[] = ['a'=>$i,1=>$i,'c'=>$i,3=>$i,'e'=>$i,5=>$i,'g'=>$i,7=>$i,'i'=>$i];
    }
    return $out;
}
function capacityMixedValues(int &$value): array {
    return ['a' => $value++, 1 => $value++, 'c' => $value++, 3 => $value++,
        'e' => $value++, 5 => $value++, 'g' => $value++, 7 => $value++, 'i' => $value++];
}
function main(): void {
    var_dump(capacityNonzeroStart() === [1, 2, 3]);
    foreach ([0, 1, 8, 9, 64, 1024] as $size) {
        $rows = capacityForValues((int)$size);
        var_dump(count($rows) === $size);
        if ($size > 0) { var_dump($rows[0] === 1 && $rows[$size - 1] === ($size - 1) * 3 + 1); }
    }
    var_dump(capacityForValues(-1) === [], capacityForeachValues([]) === []);
    var_dump(capacityForeachValues(['x' => 3, 7 => 5]) === [4, 6]);
    $rows = capacityConstantValues();
    $copy = $rows;
    $alias =& $rows;
    $alias[] = 64;
    var_dump(count($copy) === 64, count($rows) === 65, $rows[64] === 64);
    var_dump(capacityFilteredValues([-1, 0, 7, 9]) === [7, 9]);
    $value = 10;
    $first = capacityMixedValues($value);
    $second = capacityMixedValues($value);
    var_dump($first === ['a'=>10,1=>11,'c'=>12,3=>13,'e'=>14,5=>15,'g'=>16,7=>17,'i'=>18]);
    var_dump($second['a'] === 19, $value === 28);
    $input = array_fill(0, 64, ['n' => 1]);
    $copied = capacityCopyValues($input);
    $copied[0]['n'] = 7;
    var_dump($input[0] === ['n' => 1], $copied[1] === ['n' => 1]);
    global $capacitySource;
    $capacitySource = range(0, 63);
    $mapped = capacityMapValues($capacitySource);
    var_dump($mapped === range(1, 64), count($capacitySource) === 128);
    $all = capacityRepeatedMixed(3);
    $all[0]['a'] = 99;
    var_dump($all[1]['a'] === 1 && $all[2]['a'] === 2);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
