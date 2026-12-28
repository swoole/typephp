--TEST--
String consumers on array elements preserve binary delimiters, case folding and exceptions
--FILE--
<?php
declare(strict_types=1);
function main(): void
{
    $units = ['aa', "A\0b", "\xff", ''];
    $to = ['b', '12345', '', '-'];
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $sum += strlen(str_repeat($units[$i & 3], ($i & 7) + 1));
        $sum += strlen(str_ireplace($units[$i], $to[$i], "aaAaAa\0B-" . $units[$i] . '-' . ($i & 7)));
        try {
            $parts = explode($units[$i], 'x' . $units[$i] . $i . $units[$i] . 'y');
            echo $parts[1], ' ', $sum, "\n";
        } catch (ValueError $e) {
            echo "empty delimiter\n";
        }
    }
    $mixed = ['a', 1];
    for ($i = 0; $i < 2; ++$i) {
        try {
            echo strlen(str_repeat($mixed[$i], 3)), "\n";
        } catch (TypeError $e) {
            echo "invalid string\n";
        }
    }
}
?>
--EXPECT--
0 11
1 35
2 49
empty delimiter
3
invalid string
