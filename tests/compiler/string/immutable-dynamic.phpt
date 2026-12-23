--TEST--
Dynamic writes reject immutable string offsets, including nested and referenced values
--FILE--
<?php
function mutate(mixed $text): void {
    try { $text[1] = 'z'; } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try { $text[0] .= 'z'; } catch (Error $e) { echo "concat\n"; }
    try { $ref =& $text[1]; } catch (Error $e) { echo "reference\n"; }
    try { $text[8] ??= 'z'; } catch (Error $e) { echo "coalesce\n"; }
    echo $text, "\n";
}
function changeValue(string &$text): void {
    $text .= '!';
}
function main(): void {
    mutate('abc');
    $rows = ['text' => 'abc'];
    try { $rows['text'][0] = 'X'; } catch (Error $e) { echo "row\n"; }
    $o = new stdClass();
    $o->value = 'abc';
    try { $o->value[0] = 'X'; } catch (Error $e) { echo "property\n"; }
    $a = 'abc';
    $old = $a;
    changeValue($a);
    echo $a, '/', $old, '/', $rows['text'], '/', $o->value, "\n";
}
?>
--EXPECT--
Cannot modify string offsets: strings are immutable
concat
reference
coalesce
abc
row
property
abc!/abc/abc/abc
