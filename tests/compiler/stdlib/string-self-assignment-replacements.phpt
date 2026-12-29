--TEST--
Equal-width replacement chains keep method order and reject late mismatches before any writes
--FILE--
<?php
declare(strict_types=1);

function replaceChain(string $from, string $to): string {
    $text = str_repeat('old', 3);
    return $text = $text->replace('old', 'new')->iReplace($from, $to);
}

function lateMismatch(string $from, string $to): string {
    $text = str_repeat('a', 5);
    return $text = str_replace($from, $to, str_replace('aa', 'ba', $text));
}

function clipReplacement(string $from, string $to): string {
    $text = str_repeat(' old ', 2);
    return $text = $text->trim()->replace($from, $to)->substr(1, -1);
}

function main(): void {
    echo replaceChain('NEW', 'xyz'), ' ', replaceChain('new', '!'), "\n";
    echo lateMismatch('ba', 'X'), ' ', lateMismatch('', ''), "\n";
    echo '|', clipReplacement('old', 'new'), '|', clipReplacement('old', 'word'), "|\n";
    $text = str_repeat('a', 7);
    $text = str_replace('aa', 'bb', substr($text, 1, 3));
    echo $text, "\n";
    $text = str_repeat('ABab', 2);
    $text = str_replace('x', 'y', str_replace('ab', 'xx', strtolower($text)));
    echo $text, "\n";
    $text = str_repeat("a\0", 3);
    $text = str_ireplace("A\0", "\0b", substr($text, 0, -1));
    echo bin2hex($text), "\n";
    $text = str_repeat('aaOKaa', 2);
    $text = trim(str_replace('aa', '  ', $text));
    echo '|', $text, "|\n";
    $saved = $text;
    $text = str_replace('OK', 'xy', trim($text));
    echo '|', $saved, '|', $text, "|\n";
    $text = str_repeat('a', 4);
    $text = str_replace('bbbb', $text, str_replace('aa', 'bb', $text));
    echo $text, "\n";
}
?>
--EXPECT--
xyzxyzxyz !!!
XXa babaa
|ew  ne|ord  wor|
bba
yyyyyyyy
0062006261
|OK    OK|
|OK    OK|xy    xy|
aaaa
