--TEST--
Internal exception constructors keep the previous throwable, named arguments and handler errors
--FILE--
<?php
function main(): void {
    $previous = new Error('previous');
    $outer = new Exception('outer', 7, $previous);
    echo $outer->getMessage(), ' ', $outer->getCode(), ' ', $previous->getMessage(), "\n";
    var_dump($previous === $outer->getPrevious());
    $named = new Exception(code: 4, message: 'named');
    echo $named->getMessage(), ' ', $named->getCode(), "\n";
    try {
        $invalid = new Exception('invalid', 0, new stdClass());
    } catch (TypeError $e) {
        echo "invalid\n";
    }
    try {
        throw new Exception('next');
    } catch (Throwable $e) {
        echo $e->getMessage(), "\n";
    }
}
?>
--EXPECT--
outer 7 previous
bool(true)
named 4
invalid
next
