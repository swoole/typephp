--TEST--
Equal-width replacements preserve binary string lengths and evaluate the subject once
--FILE--
<?php
function tailPart(): string { echo "tail\n"; return 'Ab'; }
function lengths(string $str): void {
    echo strlen(str_ireplace('a', 'x', $str)), "\n";
    echo strlen(str_replace("a\0", 'XY', $str)), "\n";
    echo strlen(str_ireplace('A', 'x', $str . tailPart())), "\n";
    echo strlen(str_ireplace('a', 'xx', $str)), "\n";
    $count = 0;
    echo strlen(str_ireplace('a', 'x', $str, $count)), ' ', $count, "\n";
}
function main(): void { lengths("Aa\0b"); }
?>
--EXPECT--
4
4
tail
6
6
4 2
