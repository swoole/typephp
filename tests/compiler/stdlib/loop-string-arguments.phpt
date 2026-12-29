--TEST--
Array needles terminate compiler fallback and preserve string and array semantics
--FILE--
<?php
function main(): void {
    $source = "a\0bc";
    $needles = ['a', 'bc', '', "\0"];
    $offsets = [-8, -2, 1, 8];
    for ($i = 0; $i < 4; ++$i) {
        $off = (int)$offsets[$i];
        $len = $i - 2;
        $mask = str_contains($source, $needles[$i & 3]) ? 1 : 0;
        $mask += str_starts_with($source, $needles[$i]) ? 2 : 0;
        $mask += str_ends_with($source, $needles[$i]) ? 4 : 0;
        $mask += strpos($source, $needles[$i]) === false ? 8 : 0;
        echo $mask, ' ', bin2hex(str_replace($needles[$i], 'zz', $source)), ' ',
            bin2hex(substr_replace($source, 'Z', $off, $len)), ' ',
            bin2hex(substr_replace($source, 'XY', $off)), "\n";
    }
    $sets = [['a', 'c'], ['b']];
    for ($i = 0; $i < 2; ++$i) {
        echo bin2hex(str_replace($sets[$i], '-', $source)), "\n";
    }
}
?>
--EXPECT--
3 7a7a006263 5a6263 5859
5 61007a7a 61005a63 61005859
7 61006263 615a006263 615859
1 617a7a6263 610062635a 610062635859
2d00622d
61002d63
