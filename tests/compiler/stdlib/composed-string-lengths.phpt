--TEST--
String length consumers preserve binary matches, key casts, cursors, conversions and PCRE outputs
--FILE--
<?php
class JoinText {
    public function __toString(): string { echo "convert\n"; return "AB"; }
}
function lengths(array $a, string $glue): array {
    return [strlen((string)array_key_first($a)), strlen((string)array_key_last($a)), strlen(implode($glue, $a))];
}
function replaceSize(string $needle, string $replacement, string $s): int {
    return strlen(str_replace($needle, $replacement, $s));
}
function main(): void {
    $bad = 0;
    $replace = 'str_replace';
    foreach (['', "a\0a", 'aaa', 'aa', 'Q', "\0"] as $needle) {
        foreach (['', "X\0Y", 'x', 'longer'] as $replacement) {
            foreach (['', 'aaaaaaa', "a\0aa\0a", 'QbbbQ'] as $s) {
                if (replaceSize($needle, $replacement, $s) !== strlen($replace($needle, $replacement, $s))) { ++$bad; }
            }
        }
    }
    var_dump($bad);
    foreach ([[], [''], [0 => 'x', 20 => 'y'], [-12 => 'ab', "a\0b" => 'c'], ['a', 12, null],
        [new JoinText(), 'b']] as $row) {
        echo implode(':', lengths($row, "..")), "\n";
    }
    $a = ['first', 'middle', 'last', 'end'];
    unset($a[0], $a[3]);
    next($a);
    $before = key($a);
    echo implode(':', lengths($a, "\0")), ':', $before, ':', key($a), "\n";
    for ($i = 0; $i < 3; ++$i) {
        $ok = preg_match('/[12]/', 'id' . ($i & 7), $m);
        echo $ok, ':', $m[0] ?? '-', "\n";
    }
}
?>
--EXPECT--
int(0)
0:0:0
1:1:0
1:2:4
3:3:5
1:1:7
convert
1:1:5
1:1:11:2:2
0:-
1:1
1:2
