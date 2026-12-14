--TEST--
Mixed string slicing, replacement and splitting preserve bounds, binary data, limits and errors
--FILE--
<?php
declare(strict_types=1);

function sliceAndSplit(mixed $s, int $offset, int $length, int $limit, int $index): void {
    echo bin2hex(substr($s, $offset)), '/', bin2hex(substr($s, $offset, $length)), "\n";
    echo json_encode(explode("::", $s, $limit)), ' ', bin2hex(explode("::", $s, $limit)[$index]), "|", "\n";
    echo bin2hex(str_replace("::", "\0", $s)), '/', bin2hex(str_replace('', 'ignored', $s)), "\n";
}

function main(): void {
    sliceAndSplit("ab::\0c::d", -6, -1, 2, 1);
    sliceAndSplit("::a::b::", PHP_INT_MIN, PHP_INT_MAX, -1, 2);
    sliceAndSplit('', 2, 4, 0, 0);
    foreach (['x,y,z', 'x,'] as $v) {
        echo explode(',', $v)[1], '|', json_encode(explode(',', $v)), '|', substr($v, -2, 1), "\n";
        echo (int)isset(explode(',', $v)[8]), ' ', explode(',', $v)[8] ?? 'missing', "\n";
        try { echo explode('', $v)[0]; } catch (ValueError $e) { echo "empty separator\n"; }
    }
    foreach ([['foo'=>'abc', 9=>'az'], ['a']] as $v) {
        echo json_encode(str_replace('a', 'XX', $v)), "\n";
        try { echo substr($v, 1); } catch (TypeError $e) { echo "slice "; }
        try { echo explode(',', $v)[0]; } catch (TypeError $e) { echo "token "; }
        try { echo count(explode('', $v)); } catch (TypeError $e) { echo "split\n"; }
    }
}
?>
--EXPECT--
3a00633a3a64/3a00633a3a
["ab","\u0000c::d"] 00633a3a64|
61620000630064/61623a3a00633a3a64
3a3a613a3a623a3a/3a3a613a3a623a3a
["","a","b"] 62|
0061006200/3a3a613a3a623a3a
/
[""] |
/
y|["x","y","z"]|,
0 missing
empty separator
|["x",""]|x
0 missing
empty separator
{"foo":"XXbc","9":"XXz"}
slice token split
["XX"]
slice token split
