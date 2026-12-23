--TEST--
Discarded integer coalescing assignments preserve falsey values, references, COW and lazy RHS
--FILE--
<?php
function main(): void {
    $a = ['a' => null, 'b' => false, 'c' => '', 'd' => 0];
    $ref = null;
    $a['r'] =& $ref;
    $orig = $a;
    $calls = 0;
    for ($i = 7; $i < 10; $i++) {
        $a['a'] ??= $i;
        $a['b'] ??= $i;
        $a['c'] ??= $i;
        $a['d'] ??= $i;
        $a['r'] ??= $i;
        $a[3] ??= $i;
        $a['e'] ??= $i;
        $a['a'] ??= ++$calls;
        $a['f'] = null;
        $a['f'] ??= $i;
    }
    echo json_encode($orig), "\n", json_encode($a), "\n", $ref, '/', $calls, "\n";
    $items = ['value' => '8', 'other' => 4];
    $sum = 0;
    for ($j = 1; $j <= 3; $j++) {
        $items['value'] ??= $j;
        $sum += $items['value'];
        $items['value'] = null;
        $items['value'] ??= $j;
        $sum += $items['other'];
    }
    echo $sum, "\n";
}
?>
--EXPECT--
{"a":null,"b":false,"c":"","d":0,"r":7}
{"a":7,"b":false,"c":"","d":0,"r":7,"3":7,"e":7,"f":9}
7/0
23
