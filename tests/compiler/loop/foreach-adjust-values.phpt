--TEST--
In-place integer adjustments preserve foreach values, references and COW
--FILE--
<?php
class AdjustGroup {
    public array $values = [];
    public ?AdjustGroup $child = null;
}
function main(): void {
    $o = new AdjustGroup();
    $o->child = new AdjustGroup();
    $o->child->values = [2 => 7, 's' => 2, 't' => -8];
    $old = $o->child->values;
    $sum = 0;
    for ($i = 0; $i < 5; ++$i) {
        if ($i === 2) {
            $o->child->values['t'] =& $o->child->values['s'];
        } elseif ($i === 3) {
            $o->child->values = ['a' => 3, 'b' => '4'];
        } elseif ($i === 4) {
            $o->child->values = [];
        }
        foreach ($o->child->values as $key => $value) {
            $o->child->values[$key] = $value + 3;
            $sum += $o->child->values[$key];
        }
        echo json_encode([$sum, $key, $value, $o->child->values, $old]), "\n";
    }
}
?>
--EXPECT--
[10,"t",-8,{"2":10,"s":5,"t":-5},{"2":7,"s":2,"t":-8}]
[29,"t",-5,{"2":13,"s":8,"t":-2},{"2":7,"s":2,"t":-8}]
[70,"t",11,{"2":16,"s":14,"t":14},{"2":7,"s":2,"t":-8}]
[83,"b","4",{"a":6,"b":7},{"2":7,"s":2,"t":-8}]
[83,"b","4",[],{"2":7,"s":2,"t":-8}]
