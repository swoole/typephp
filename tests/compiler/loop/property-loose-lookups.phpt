--TEST--
Loose property searches preserve numeric string comparisons, mixed values and child defaults
--FILE--
<?php
class SearchTable {
    public array $entries = ['a' => 1, 'b' => 2, 'c' => 3];
    public static array $shared = ['01', '2e0', 3];
    public ?SearchTable $child = null;
}
function main(): void {
    $t = new SearchTable();
    $t->child = new SearchTable();
    $keys = ['01', '1e0', '2', 'abc'];
    $t->entries = ['one' => '1', 'two' => '02', 'three' => 'abc'];
    for ($i = 0; $i < 4; $i++) {
        $a = array_search($keys[$i], $t->entries ?? [], false);
        $b = array_search($keys[$i], $t->entries ?? [], true);
        $c = array_keys($t->entries ?? [], (string)($i & 3));
        $d = in_array((string)($i & 3), SearchTable::$shared ?? [], false);
        $e = array_search($i, $t->child->entries ?? [], true);
        echo json_encode([$a, $b, $c, $d, $e]), "\n";
        if ($i === 1) {
            $t->child = null;
            $t->entries = [false, '2' => 2, 'tail' => 'abc'];
        }
    }
}
?>
--EXPECT--
["one",false,[],false,false]
["one",false,["one"],true,"a"]
[2,false,[2],true,false]
["tail","tail",[],true,false]
