--TEST--
Integer length and base conversions preserve signs, binary suffixes and promoted results
--FILE--
<?php
function main(): void {
    $str = 'abcdef';
    for ($i = -2; $i < 3; ++$i) {
        echo strlen(strval($i) . ":\0"), ' ', strlen('p' . (string) $i), ' ';
        echo strlen(substr_replace($str, '!', $i * 2, $i + 1)), "\n";
        if ($i < 0) {
            var_dump(is_float(hexdec(dechex($i))), is_float(octdec(decoct($i))), is_float(bindec(decbin($i))));
        } else {
            echo hexdec(dechex($i)), ' ', octdec(decoct($i)), ' ', bindec(decbin($i)), "\n";
        }
    }
}
?>
--EXPECT--
4 3 4
bool(true)
bool(true)
bool(true)
4 3 7
bool(true)
bool(true)
bool(true)
3 2 6
0 0 0
3 2 5
1 1 1
3 2 5
2 2 2
