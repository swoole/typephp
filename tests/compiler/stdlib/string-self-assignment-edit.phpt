--TEST--
Case-insensitive replacement, slicing, decoding and reversal preserve PHP self-assignment semantics
--FILE--
<?php
declare(strict_types=1);

function editText(string $text, string $from, string $to): string {
    return $text = str_ireplace($from, $to, $text);
}

function main(): void {
    $text = str_repeat('aA', 2) . 'a';
    $text = $text->iReplace('Aa', 'XY');
    echo $text, ' ', editText('AaAa', 'a', 'xy'), "\n";
    $count = 0;
    $text = str_ireplace('xy', 'zz', $text, $count);
    echo $text, ' ', $count, "\n";
    $text = str_repeat(" 123A%00+\\0B \n", 1);
    $text = $text->rTrim();
    $text = ltrim($text, ' 0..9');
    $text = $text->urlDecode();
    $text = $text->stripSlashes();
    echo bin2hex($text), "\n";
    $saved = $text;
    $text = $text->reverse();
    echo bin2hex($text), ' ', bin2hex($saved), "\n";
    $text = substr($text, -4, -1);
    $text = $text->trim();
    echo strlen($text), "\n";
    $text = str_repeat('abc', 3);
    $keys = [$text => 1];
    unset($keys);
    $text = $text->substr(0, -3);
    $keys = ['abcabc' => 2];
    echo $keys[$text] ?? 0, "\n";
    $offset = 1;
    $text = substr($text, $offset++, null);
    echo $text, ' ', $offset, "\n";
    $alias =& $text;
    $alias = strrev($alias);
    echo $text, ' ', $alias, "\n";
}
?>
--EXPECT--
XYXYa xyxyxyxy
zzzza 2
4100200042
4200200041 4100200042
0
2
bcabc 2
cbacb cbacb
