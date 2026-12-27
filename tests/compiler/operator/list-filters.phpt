--TEST--
List predicates preserve strict scalar identity, truth tests, updates, reference elements and final targets
--FILE--
<?php
declare(strict_types=1);

function checkList(array $values, mixed $item): void
{
    $sum = -1;
    foreach ($values as $item) {
        if (isset($item) && $item !== '') { ++$sum; }
    }
    echo $sum, ' ', gettype($item), "\n";
    foreach ($values as $item) {
        if (!empty($item)) { $sum++; }
    }
    echo $sum, ' ';
    foreach ($values as $item) {
        if ($item === null || $item === '0' || false === $item) { ++$sum; }
    }
    echo $sum, ' ';
    foreach ($values as $item) {
        if (in_array($item, ['x', 0, true, null], true)) { ++$sum; }
    }
    echo $sum, ' ';
    foreach ($values as $item) {
        if (is_string($item) && $item !== '0' && $item !== '') { ++$sum; }
    }
    echo $sum, ' ';
    foreach ($values as $item) {
        if ($item) { ++$sum; }
    }
    echo $sum, ' ', gettype($item), "\n";
    var_dump($item);
}

function references(mixed $ref): void
{
    $values = [true, false, 0, '0', &$ref];
    checkList($values, null);
    $ref = 'x';
    checkList($values, null);
}

function main(): void
{
    checkList([], 'keep');
    checkList([false, 0, 0.0, '', '0', null, [], [2], 2.5, '00', "x\0y", true, 'x'], null);
    checkList([[], true, 3, ['x']], null);
    checkList([new stdClass(), [], false], 'old');
    checkList(['x' => 1, 'y' => null], false);
    $values = [1, 'x', false, 0];
    unset($values[1]);
    checkList($values, null);
    references(0);
}
?>
--EXPECT--
-1 string
-1 -1 -1 -1 -1 string
string(4) "keep"
10 string
16 19 23 26 32 string
string(1) "x"
3 array
6 6 7 7 10 array
array(1) {
  [0]=>
  string(1) "x"
}
2 boolean
3 4 4 4 5 boolean
bool(false)
0 NULL
1 2 3 3 4 NULL
NULL
2 integer
3 4 5 5 6 integer
int(0)
4 integer
5 7 10 10 11 integer
int(0)
4 string
6 8 11 12 14 string
string(1) "x"
