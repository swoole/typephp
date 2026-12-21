--TEST--
String operations preserve binary bytes, errors, evaluation order and encoding settings
--FILE--
<?php
declare(strict_types=1);

final class StringInput {
    public int $length = 3;
    public function __get(string $name): mixed {
        echo 'read ', $name, "\n";
        $this->length = 5;
        return " x ";
    }
}

function readStrings(mixed $row): void {
    echo trim(substr($row->value, 0, 3)), "\n";
    echo str_pad($row->value, $row->length, '.'), "\n";
    echo strtr($row->value, ' x', 'yz'), "\n";
    echo htmlspecialchars($row->value), "|\n";
}

function printStrings(mixed $input, mixed $times): void {
    echo bin2hex(trim(substr($input, -8, -1), "a..c\0")), "\n";
    echo bin2hex(ltrim(substr($input, 1))), "\n";
    echo bin2hex(rtrim(substr($input, -6))), "\n";
    echo bin2hex(str_repeat($input, $times)), "\n";
    echo bin2hex(str_pad($input, 14, "0\0x", STR_PAD_BOTH)), "\n";
    echo bin2hex(strtr($input, "aa\0\xff-", "12Zx")), "\n";
    echo bin2hex($input), "\n";
}

function encoding(mixed $input): void {
    echo bin2hex(htmlspecialchars($input)), "\n";
    echo bin2hex(htmlspecialchars($input, ENT_QUOTES, 'UTF-8', false)), "\n";
    echo bin2hex(htmlspecialchars($input, ENT_QUOTES, 'ISO-8859-1')), "\n";
}

function invalidString(mixed $value): void {
    try { str_repeat($value, 2); } catch (TypeError $e) { echo "repeat\n"; }
    try { str_pad($value, 3); } catch (TypeError $e) { echo "pad\n"; }
    try { strtr($value, 'ab', 'cd'); } catch (TypeError $e) { echo "translate\n"; }
    try { htmlspecialchars($value); } catch (TypeError $e) { echo "html\n"; }
    try { trim(substr($value, 1)); } catch (TypeError $e) { echo "slice\n"; }
}

function invalidOptions(mixed $text, mixed $times): void {
    try { str_repeat($text, $times); } catch (TypeError $e) { echo "times\n"; }
    try { str_repeat($text, -1); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
    try { str_pad($text, 9, ''); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
    try { str_pad($text, 9, 'x', 77); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
    echo str_pad($text, -1, '', 77), "\n";
    echo strtr($text, ['ab' => 'X', 'a' => 'Y']), "\n";
}

function main(): void {
    $fields = new StringInput();
    readStrings($fields);
    printStrings("ab\0\xff-xy\0c", 2);
    printStrings('ab', 0);
    encoding("\xff<&amp;");
    $old = ini_set('default_charset', 'ISO-8859-1');
    encoding("\xff<&amp;");
    ini_set('default_charset', (string)$old);
    invalidString([]);
    invalidOptions('abc', '2');
}
?>
--EXPECT--
read value
x
read value
 x ..
read value
yzy
read value
 x |
ff2d7879
6200ff2d78790063
ff2d78790063
616200ff2d78790063616200ff2d78790063
3000616200ff2d78790063300078
32625a782d78795a63
616200ff2d78790063

62
6162

3000783000786162300078300078
3262
6162
efbfbd266c743b26616d703b616d703b

ff266c743b26616d703b616d703b
ff266c743b26616d703b616d703b

ff266c743b26616d703b616d703b
repeat
pad
translate
html
slice
times
str_repeat(): Argument #2 ($times) must be greater than or equal to 0
str_pad(): Argument #3 ($pad_string) must not be empty
str_pad(): Argument #4 ($pad_type) must be STR_PAD_LEFT, STR_PAD_RIGHT, or STR_PAD_BOTH
abc
Xc
