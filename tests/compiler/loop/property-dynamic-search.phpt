--TEST--
Dynamic property searches preserve strict decimal strings, loose comparisons and binary offsets
--FILE--
<?php
class NeedleData {
    public array $items = ['x' => '01', 'y' => '1e0', 'z' => '1', -1 => '0', 'q' => '-0'];
    public string $text = "ab\0cd";
}
function main(): void {
    $o = new NeedleData();
    $needles = ['1','01','0','a'];
    $parts = ['b', '', "\0c", 'x'];
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        $a = array_search((string)($i & 1), $o->items ?? [], true);
        $b = in_array($i & 3, $o->items ?? [], false);
        $c = array_keys($o->items ?? [], $needles[$i & 3]);
        $d = array_keys($o->items ?? [], $needles[$i & 3], true);
        $p = strpos($o->text, $parts[$i & 3]);
        $sum += strlen(substr($o->text, $i & 3, -1));
        echo json_encode([$a, $b, $c, $d, $p, $sum]), "\n";
        if ($i === 1) {
            $o->items = ['text' => '2e0', 'int' => 1, 'bool' => false, 'empty' => ''];
        }
    }
}
?>
--EXPECT--
[-1,true,["x","y","z"],["z"],1,4]
["z",true,["x","y","z"],["x"],0,7]
[false,true,["bool"],[],2,9]
[false,false,[],[],false,10]
