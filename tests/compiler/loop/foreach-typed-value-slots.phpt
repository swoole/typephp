--TEST--
By-value foreach keeps typed locals, destructuring, references and source snapshots independent
--FILE--
<?php

function totals(mixed $rows): void
{
    $value = -1;
    $sum = 0;
    foreach ($rows as $key => $value) {
        echo $key, '=', $value, '|';
        $sum += $value;
    }
    echo $sum, ':', $value, "\n";
}

function typedKeys(mixed $rows): void
{
    $key = -1;
    $value = 0;
    foreach ($rows as $key => $value) {
        echo $key, '=', $value, '|';
    }
    echo "\n";
}

function referencedElement(mixed $next): void
{
    $values = [1, &$next];
    $number = 0;
    foreach ($values as $number) {
        echo $number, '|';
        $next = 7;
        $number = 42;
    }
    echo $next, "\n";
}

function main(): void
{
    $source = [10, 20, 30];
    unset($source[1]);
    totals($source);
    totals([]);
    totals((object) ['a' => 40]);
    totals(new ArrayIterator(['b' => 50]));
    typedKeys($source);
    typedKeys(new ArrayIterator([3 => 60]));

    referencedElement(2);

    $text = '';
    foreach (['abc', 'def'] as $text) {
        echo $text, '|';
    }
    $part = [];
    $pairs = [[1, 2], [3, 4]];
    foreach ($pairs as $part) {
        $part[0] = 9;
    }
    foreach ($pairs as $index => [$a, $b]) {
        echo $index, '=', $a, ',', $b, '|';
    }
    echo $part[0], "\n";

    $total = 0.0;
    $fraction = 0.0;
    foreach ([0.5, 1.25] as $fraction) {
        $total += $fraction;
    }
    $flag = false;
    foreach ([false, true] as $flag) {
    }
    var_dump($total, $flag);
}
?>
--EXPECT--
0=10|2=30|40:30
0:-1
a=40|40:40
b=50|50:50
0=10|2=30|
3=60|
1|7|7
abc|def|0=1,2|1=3,4|9
float(1.75)
bool(true)
