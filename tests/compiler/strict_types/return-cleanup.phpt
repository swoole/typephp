--TEST--
Strict scalar returns restore error reporting after evaluating the return operand
--FILE--
<?php
function decodeValue(string $text): int
{
    return @json_decode($text);
}

function main(): void
{
    $before = error_reporting(E_ALL);
    var_dump(decodeValue('42'));
    var_dump(error_reporting() === E_ALL);
    try {
        decodeValue('"wrong type"');
    } catch (TypeError $e) {
        echo "type error\n";
    }
    var_dump(error_reporting() === E_ALL);
    error_reporting($before);
}
?>
--EXPECT--
int(42)
bool(true)
type error
bool(true)
