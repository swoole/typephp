--TEST--
Local string concatenation keeps value snapshots, binary data and assignment results
--FILE--
<?php
function concatenateLocal(string $prefix, string $first, string $second): void
{
    $out = 'seed';
    $out = $prefix . $first;
    $copy = $out;
    $keys = [$out => true];
    $out = $prefix . $second;
    var_dump(bin2hex($copy), bin2hex($out), isset($keys[$out]), isset($keys[$copy]));
    $out = $prefix . $first;
    var_dump(bin2hex($out), isset($keys[$out]));
    $out = $out . $second;
    $out = $prefix . $out;
    var_dump(bin2hex($out));
    $value = ($out = $first . $second);
    $out = $second . $first;
    var_dump(bin2hex($value), bin2hex($out));
}
function main(): void
{
    concatenateLocal("a\0", '01', '23');
    concatenateLocal('x', '', 'long');
}
?>
--EXPECT--
string(8) "61003031"
string(8) "61003233"
bool(false)
bool(true)
string(8) "61003031"
bool(true)
string(16) "6100610030313233"
string(8) "30313233"
string(8) "32333031"
string(2) "78"
string(10) "786c6f6e67"
bool(false)
bool(true)
string(2) "78"
bool(true)
string(12) "78786c6f6e67"
string(8) "6c6f6e67"
string(8) "6c6f6e67"
