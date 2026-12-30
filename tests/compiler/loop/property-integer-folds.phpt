--TEST--
Property reductions preserve keys, break depth, mixed fallback and empty loop bindings
--FILE--
<?php
class PairTable {
    public array $left = ['first' => 2, 'x' => 5, 'last' => 9];
    public array $right = [2, 4, 8];
}

function main(): void {
    $t = new PairTable();
    $total = 0;
    for ($i = 0; $i < 4; $i++) {
        foreach ($t->left as $k => $v) {
            $total += strlen((string)$k) + ($v ?? 0);
        }
        foreach ($t->left as $x) {
            foreach ($t->right as $y) {
                if ($x + $y > 10) {
                    break 2;
                }
                $total += $x - $y;
            }
        }
        echo json_encode([$total, $k, $v, $x, $y]), "\n";
        if ($i === 0) {
            $t->right = ['a' => 2, 'b' => '4', 'c' => 8];
        } elseif ($i === 1) {
            $t->right = [];
            $t->left = ['q' => null, 'p' => 7];
        } else {
            $t->left = [];
        }
    }
}
?>
--EXPECT--
[22,"last",9,5,8]
[44,"last",9,5,8]
[53,"p",7,7,8]
[53,"p",7,7,8]
