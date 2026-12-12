--TEST--
Native integer arithmetic matches boxed Zend coercion, diagnostics and exceptions
--FILE--
<?php
function nativeIntegerArithmetic(mixed $left, int $right): array
{
    return [$left + $right, $left - $right, $left * $right, $right + $left];
}
function boxedIntegerArithmetic(mixed $left, mixed $right): array
{
    return [$left + $right, $left - $right, $left * $right, $right + $left];
}
function integerArithmeticOutcome(mixed $left, int $right, bool $native, bool $throw): array
{
    $warnings = [];
    set_error_handler(function (int $severity, string $message, string $file, int $line) use (&$warnings, $throw): bool {
        $warnings[] = [$severity, $message];
        if ($throw) { throw new RuntimeException($message); }
        return true;
    });
    try {
        $result = $native ? nativeIntegerArithmetic($left, $right) : boxedIntegerArithmetic($left, $right);
    } catch (Throwable $error) {
        $result = [get_class($error), $error->getMessage()];
    } finally {
        restore_error_handler();
    }
    return [serialize($result), $warnings];
}
function main(): void
{
    $values = ['0', '-0.0', '  +42\t', "  +42\t\n", '2.5', '2e3', '1e-999', '-1e-999',
        '1e309', '-1e309', '9223372036854775807', '-9223372036854775808', '9223372036854775808',
        '-9223372036854775809', '12tail', '2.5 tail', "12\0tail", '', 'word', true, false, null,
        3, 2.5, -0.0, [], new stdClass()];
    $ok = true;
    foreach ($values as $value) {
        foreach ([0, 5, -1, PHP_INT_MAX, PHP_INT_MIN] as $right) {
            foreach ([false, true] as $throw) {
                $native = integerArithmeticOutcome($value, $right, true, $throw);
                $boxed = integerArithmeticOutcome($value, $right, false, $throw);
                if ($native !== $boxed) { $ok = false; }
            }
        }
    }
    var_dump($ok);
    $source = '2.5';
    $reference =& $source;
    var_dump(nativeIntegerArithmetic($reference, 5) === [7.5, -2.5, 12.5, 7.5], $source === '2.5');
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
