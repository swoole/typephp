--TEST--
String self-assignments preserve bytes, assignment results, evaluation order and shared values
--FILE--
<?php
declare(strict_types=1);

function translateSelf(string $text, string $from, string $to): string {
    return $text = strtr($text, $from, $to);
}

function changePart(string $text, string $replacement, int $offset, int $length): string {
    return $text = substr_replace($text, $replacement, $offset, $length);
}

function main(): void {
    $text = str_repeat('aB', 3);
    $snapshot = $text;
    $text = $text->upperFirst();
    echo $text, ' ', $snapshot, "\n";
    $text = lcfirst($text);
    echo $text, "\n";
    $text = strtoupper($text);
    echo $text, "\n";
    $keys = [$text => true];
    unset($keys);
    $text = $text->lower();
    $lookup = ['ababab' => 42];
    echo $text, ' ', $lookup[$text] ?? 0, "\n";
    $text = $text->substrReplace("X\0", -2);
    echo bin2hex($text), "\n";
    echo changePart('abcdef', 'XY', -4, -2), ' ', changePart('abcdef', 'Z', 2, 3), "\n";
    echo changePart('abcdef', 'XY', 4, 99), ' ', changePart('ab', '!', 8, 2), "\n";
    echo translateSelf('abba', 'aba', 'XYZ'), ' ', translateSelf('abc', 'abc', 'xy'), "\n";
    echo bin2hex(translateSelf("a\0b", "a\0", "\0z")), "\n";
    $input = str_repeat('ab', 2);
    $input = strtr($input, $input, '1234');
    echo $input, "\n";
    $offset = 1;
    $input = substr_replace($input, 'x', $offset++, 1);
    echo $input, ' ', $offset, "\n";
    $alias =& $input;
    $alias = strtoupper($alias);
    echo $input, ' ', $alias, "\n";
}
?>
--EXPECT--
ABaBaB aBaBaB
aBaBaB
ABABAB
ababab 42
616261625800
abXYef abZf
abcdXY ab!
ZYYZ xyc
007a62
3434
3x34 2
3X34 3X34
