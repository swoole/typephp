--TEST--
String comparisons preserve binary spans, numeric equality, offset bounds and ASCII case
--FILE--
<?php
declare(strict_types=1);

function sliceMatches(mixed $s, int $start, int $length): array {
    return [
        substr($s, $start, $length) === "a\0b",
        '' == substr($s, $start, $length),
        substr($s, $start) !== 'b',
    ];
}

function main(): void {
    $errors = 0;
    foreach (["a\0b", "xa\0by", '', 'b', "\xff"] as $s) {
        foreach ([PHP_INT_MIN, -5, -1, 0, 1, 2, 4, PHP_INT_MAX] as $start) {
            foreach ([PHP_INT_MIN, -2, -1, 0, 1, 3, 4, PHP_INT_MAX] as $length) {
                $piece = substr($s, $start, $length);
                $tail = substr($s, $start);
                if (sliceMatches($s, $start, $length) !== [$piece === "a\0b", '' == $piece, $tail !== 'b']) {
                    ++$errors;
                }
            }
        }
    }
    echo $errors, "\n";
    foreach ([" \t\0\n\v\r", "\f", " \0AbC\t", "A\0B", "\xffX", '', '0e2', '01'] as $v) {
        echo (int)(trim($v) === ''), (int)('AbC' == trim($v)), (int)(trim($v) == '1'),
             (int)(strtolower($v) === "a\0b"), (int)(strtoupper($v) == "\xffX"),
             (int)(strtolower($v) === 'AbC'), (int)(substr($v, 0, 3) == '0e1'),
             (int)(stripos($v, "a\0b") === 0), (int)(false !== stripos($v, 'bc')),
             (int)(stripos($v, '') === false), "\n";
    }
    $v = 'AbC';
    echo (int)(strtolower($v) === 'AbC'), (int)(strtoupper($v) === 'abc'), "\n";
    $n = 0;
    echo (int)(substr($v, $n++, 1) === 'A'), ':', $n, "\n";
}
?>
--EXPECT--
0
1000000000
0000000000
0100000010
0001000100
0000100000
1000000000
0000001000
0010000000
00
1:1
