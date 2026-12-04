--TEST--
bindec/hexdec/octdec edge cases: invalid input
--FILE--
<?php
$diagnostics = [];
set_error_handler(function (int $severity, string $message, string $file, int $line) use (&$diagnostics): bool {
    $diagnostics[] = [$severity, $message];
    return true;
});
var_dump(bindec(""));
var_dump(hexdec(""));
var_dump(octdec(""));
var_dump(bindec("2"));
var_dump(hexdec("G"));
var_dump(bindec("1010"));
var_dump(hexdec("A"));
var_dump(octdec("8"));
var_dump(base_convert("2", 2, 10));
restore_error_handler();
var_dump($diagnostics === array_fill(0, 4, [
    E_DEPRECATED,
    'Invalid characters passed for attempted conversion, these have been ignored',
]));
?>
--EXPECT--
int(0)
int(0)
int(0)
int(0)
int(0)
int(10)
int(10)
int(0)
string(1) "0"
bool(true)
