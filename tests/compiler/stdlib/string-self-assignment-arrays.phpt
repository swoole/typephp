--TEST--
Literal replacement lists preserve sequential matches, aliases and fallback behavior
--FILE--
<?php
declare(strict_types=1);

function normalizeBytes(string $text): string {
    return $text = $text->trim()->iReplace(['a', 'b', 'c'], ['B', 'c', 'X'])->substr(1);
}

function mapMixed(mixed $text): mixed {
    return $text = str_replace(['a', 'b'], ['b', 'c'], $text);
}

function main(): void {
    $text = str_repeat('a-b:c<d>e"f|g?h*', 2);
    $text = str_replace(['-', ':', '<', '>', '"', '|', '?', '*'], '_', $text);
    echo $text, "\n";
    $text = str_repeat('abc', 2);
    $text = $text->replace(['a', 'b', 'a'], ['b', 'c', 'd']);
    echo $text, "\n";
    $text = str_repeat('aabc', 2);
    $text = str_replace(['a', 'bb', 'X'], ['b', 'XY', 'Z'], $text);
    echo $text, "\n";
    $text = str_repeat("A\0\xff", 2);
    $text = str_replace(["\0", "\xff", 'A'], ["\xff", 'x', "\0"], $text);
    echo bin2hex($text), "\n";
    echo normalizeBytes('  AaBbCc  '), "\n";
    $text = str_repeat('a', 512) . '-' . str_repeat('a', 511);
    $saved = $text;
    $text = str_replace(['-', ':', '*'], '_', $text);
    echo $saved[512], $text[512], "\n";
    $text = str_repeat('ab', 2);
    $count = 0;
    $text = str_replace(['a', 'b'], ['b', 'c'], $text, $count);
    echo $text, ' ', $count, "\n";
    $text = str_repeat('aa', 2);
    $text = str_replace(['aa', 'ba'], ['ba', 'X'], $text);
    echo $text, "\n";
    $text = str_repeat('ab', 2);
    $text = str_replace(['a', 'b'], ['x'], $text);
    echo $text, "\n";
    echo implode('|', mapMixed(['aba', 'bbb'])), "\n";
}
?>
--EXPECT--
a_b_c_d_e_f_g_h_a_b_c_d_e_f_g_h_
cccccc
ZYbcZYbc
007878007878
XXXXX
-_
cccc 6
XX
xx
ccc|ccc
