--TEST--
Keyed copies preserve snapshots and fall back before any reference or missing key is written
--FILE--
<?php
class CopyNode {
    public array $values = [];
    public ?CopyNode $child = null;
}
function main(): void {
    $root = new CopyNode();
    $root->child = new CopyNode();
    $root->values = ['x' => 2, 5 => 3, 'y' => 5];
    $root->child->values = $root->values;
    $sum = 0;
    for ($i = 0; $i < 5; $i++) {
        if ($i === 1) {
            $root->values['x'] = 4;
        } elseif ($i === 2) {
            $root->child->values['y'] =& $root->child->values['x'];
        } elseif ($i === 3) {
            $root->values = ['y' => 11, 'new' => '4'];
        } elseif ($i === 4) {
            $root->values = [];
        }
        foreach ($root->values as $k => $v) {
            $root->child->values[$k] = $v;
            $sum += $root->child->values[$k];
        }
        echo json_encode([$sum, $k, $v, $root->values, $root->child->values]), "\n";
    }
    for ($length = 32; $length <= 33; ++$length) {
        $root->values = range(1, $length);
        $root->child->values = array_fill(0, $length, 0);
        $sum = 0;
        foreach ($root->values as $k => $v) {
            $root->child->values[$k] = $v;
            $sum += $root->child->values[$k];
        }
        echo json_encode([$sum, $k, $v, array_sum($root->child->values)]), "\n";
    }
}
?>
--EXPECT--
[10,"y",5,{"x":2,"5":3,"y":5},{"x":2,"5":3,"y":5}]
[22,"y",5,{"x":4,"5":3,"y":5},{"x":4,"5":3,"y":5}]
[34,"y",5,{"x":4,"5":3,"y":5},{"x":5,"5":3,"y":5}]
[49,"new","4",{"y":11,"new":"4"},{"x":11,"5":3,"y":11,"new":"4"}]
[49,"new","4",[],{"x":11,"5":3,"y":11,"new":"4"}]
[528,31,32,528]
[561,32,33,561]
