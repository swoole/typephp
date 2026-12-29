--TEST--
String lookup and length optimizations preserve numeric offsets, binary strings and exceptional paths
--FILE--
<?php
class StringLookupTable {
    public const VALUES = [1 => 10, '01' => 20, 'z' => null];
}
function main(): void {
    $sum = 0;
    $a = [1 => 7, '01' => null];
    $b = ['ok' => false];
    $needles = ['b', "a\0", 'aa'];
    for ($i = 0; $i < 3; ++$i) {
        $key = ['1', '01', 'z'][$i];
        $sum += StringLookupTable::VALUES[$key] ?? 7;
        $k = ($i & 1) ? '01' : '1';
        $sum += isset($a[$k], $b['ok']) ? 1 : 0;
        $sum += substr_count("aaaba\0a\0", $needles[$i]);
        $sum += strlen(str_repeat("a\0", $i) . '-' . ($i - 1));
        $s = 'abc' . $i;
        $sum += strlen(str_replace(['a', 'bb'], ['b', 'xy'], $s));
        $sum += strlen(str_replace(['a', 'bb'], ['b', ''], $s));
    }
    echo $sum, "\n";
    $empty = [''];
    for ($i = 0; $i < 1; ++$i) {
        try {
            $sum += substr_count('abc', $empty[$i]);
        } catch (ValueError $e) {
            echo "empty needle\n";
        }
        try {
            $sum += strlen(str_repeat('x', $i - 1) . ':' . $i);
        } catch (ValueError $e) {
            echo "negative repeat\n";
        }
    }
    echo $sum, "\n";
}
?>
--EXPECT--
74
empty needle
negative repeat
74
