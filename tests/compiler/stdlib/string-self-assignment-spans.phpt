--TEST--
String self-assignment chains apply trims and slices to each intermediate value in order
--FILE--
<?php
declare(strict_types=1);

function clip(string $text, int $offset, int $length): string {
    return $text = $text->trim()->substr($offset, $length)->rTrim();
}

function main(): void {
    $text = str_repeat('-Ab-C-', 2);
    $text = trim(str_replace('-', ' ', $text));
    echo '|', $text, "|\n";
    $text = str_repeat(' ab ', 2);
    $text = trim(str_replace(' ', '-', $text));
    echo '|', $text, "|\n";
    $text = str_repeat('abc', 3);
    $text = substr(substr($text, -7, null), 1, -1);
    echo $text, "\n";
    $text = str_repeat(' 12x34 ', 2);
    $text = trim(trim($text), '0..9');
    echo '|', $text, "|\n";
    $text = str_repeat('AaXbB', 2);
    $text = str_replace('x', 'a', trim(strtolower($text), 'a..b'));
    echo $text, "\n";
    $text = str_repeat("\xffA\xff", 2);
    $text = trim(str_replace("\xff", "\0", $text));
    echo bin2hex($text), "\n";
    $text = str_repeat('---', 3);
    $text = substr(trim(str_replace('-', ' ', $text)), -3);
    echo strlen($text), "\n";
    $text = str_repeat(' abc ', 2);
    $saved = $text;
    echo '|', clip($text, -6, -3), '|', $saved, "|\n";
    $offset = 1;
    $text = substr(trim($text), $offset++);
    echo '|', $text, '|', $offset, "\n";
}
?>
--EXPECT--
|Ab C  Ab C|
|-ab--ab-|
abcab
|x34  12x|
abbaaa
41000041
0
|c| abc  abc |
|bc  abc|2
