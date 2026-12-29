--TEST--
Fused string values preserve source strings, read-only aliases and ordinary fallback behavior
--FILE--
<?php
declare(strict_types=1);

function canonicalName(string $text): string {
    return $text->trim()->lower()->replace('-', '_');
}

function rewrite(string $text, string $from, string $to): string {
    return $text->replace('aa', 'ba')->replace($from, $to)->substr(1);
}

function main(): void {
    $text = str_repeat(' A-B ', 2);
    $other = strtolower(trim(str_replace('-', '_', $text)));
    echo '|', $text, '|', $other, '|', canonicalName($text), "|\n";
    $saved = $text;
    $other = $text->trim()->iReplace(['a', 'b'], ['b', 'c']);
    echo '|', $saved, '|', $text, '|', $other, "|\n";
    $text = str_repeat('a', 5);
    echo rewrite($text, 'ba', 'XY'), '|', rewrite($text, 'ba', 'X'), '|', rewrite($text, '', ''), '|', $text, "\n";
    $text = str_repeat('ab', 2);
    $alias = str_replace('XYXY', $text, str_replace('ab', 'XY', $text));
    echo $alias, '|', $text, "\n";
    $text = str_repeat("A\0", 3);
    $binary = str_replace("a\0", "\0b", strtolower(substr($text, 1, -1)));
    echo bin2hex($binary), '|', bin2hex($text), "\n";
    $text = str_repeat('a', 3);
    $one = str_replace('a', 'b', trim(substr($text, 1, 1)));
    $empty = substr(trim($text), 12);
    echo $one, '|', $empty, '|', $text, "\n";
    $n = 0;
    $offset = 1;
    $counted = str_replace('a', 'b', trim($text), $n);
    $suffix = str_replace('a', 'b', substr($text, $offset++));
    echo $counted, '|', $n, '|', $suffix, '|', $offset, '|', $text, "\n";
}
?>
--EXPECT--
| A-B  A-B |a_b  a_b|a_b  a_b|
| A-B  A-B | A-B  A-B |c-c  c-c|
YXYa|Xa|abaa|aaaaa
abab|abab
00006261|410041004100
b||aaa
bbb|3|bb|2|aaa
