--TEST--
Fused string self-assignments preserve replacement order, original trim bytes and fallback effects
--FILE--
<?php
declare(strict_types=1);

function normalizeName(string $text): string {
    return $text = $text->trim()->lower()->replace('-', '_');
}

function changeChain(mixed $text): mixed {
    return $text = str_replace('b', 'c', str_replace('a', 'b', $text));
}

function main(): void {
    $text = str_repeat(' A-B ', 2);
    $text = $text->trim()->lower()->replace('-', '_');
    echo $text, "\n";
    $shared = str_repeat(' X-Y ', 2);
    echo normalizeName($shared), '|', $shared, "|\n";
    $text = str_repeat('a-bc', 3);
    $text = str_replace('b', 'c', str_replace('a', 'b', $text));
    echo $text, "\n";
    $text = str_repeat('123abc', 2);
    $text = strtr(ltrim($text, '0..9'), 'aab', 'XYZ');
    echo $text, "\n";
    $text = str_repeat("a\0\xff", 2);
    $text = str_ireplace('A', '!', str_replace("\0", 'a', $text));
    echo bin2hex($text), "\n";
    $text = str_repeat('x', 3);
    $text = str_replace('x', ' ', trim($text));
    echo strlen($text), "\n";
    $text = str_repeat('x', 3);
    $text = trim(str_replace('x', ' ', $text));
    echo strlen($text), "\n";
    $count = 0;
    $text = str_repeat('a', 3);
    $text = str_replace('b', 'c', str_replace('a', 'b', $text, $count));
    echo $text, ' ', $count, "\n";
    echo implode('|', changeChain(['ab', 'ba'])), "\n";
}
?>
--EXPECT--
a_b  a_b
x_y  x_y| X-Y  X-Y |
c-ccc-ccc-cc
YZc123YZc
2121ff2121ff
3
0
ccc 3
cc|cc
