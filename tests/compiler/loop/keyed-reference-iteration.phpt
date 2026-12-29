--TEST--
Keyed by-reference iteration tracks holes, appended keys, layout changes and live aliases
--FILE--
<?php
function main(): void {
    $a = ['first' => 2, 9 => 1, 'skip' => 0, -4 => 5];
    unset($a['skip']);
    $seen = [];
    foreach ($a as $key => &$item) {
        $seen[] = $key;
        $item += strlen((string) $key);
        if ($key === 9) {
            $a['extra'] = 100;
        }
    }
    $item += 1;
    unset($item);
    echo json_encode([$a, $seen, $key]), "\n";
    $packed = [5, 7];
    foreach ($packed as $key => &$item) {
        $item += 1;
        if ($key === 0) {
            $packed['x'] = 11;
        }
    }
    unset($item);
    echo json_encode([$packed, $key]), "\n";
    $alias =& $key;
    foreach ($a as $key => &$item) {
        if ($key === 9) {
            break;
        }
    }
    $item = 77;
    echo json_encode([$a, $alias]), "\n";
}
?>
--EXPECT--
[{"first":7,"9":2,"-4":7,"extra":106},["first",9,-4,"extra"],"extra"]
[{"0":6,"1":8,"x":12},"x"]
[{"first":7,"9":77,"-4":7,"extra":106},9]
