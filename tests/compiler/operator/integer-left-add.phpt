--TEST--
Integer left addition preserves error operand order and compound assignment on failure
--FILE--
<?php
function accumulateItems(int $bias, array $items): int
{
    $sum = 0;
    foreach ($items as $item) {
        try {
            $sum += $bias + $item;
        } catch (Throwable $error) {
            echo $error->getMessage(), "\n";
        }
    }
    return $sum;
}
function main(): void
{
    set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
        throw new RuntimeException($message);
    });
    var_dump(accumulateItems(9, [1, [], '2', new stdClass(), '3tail', 'word', true, null]));
    restore_error_handler();
}
?>
--EXPECT--
Unsupported operand types: int + array
Unsupported operand types: int + stdClass
A non-numeric value encountered
Unsupported operand types: int + string
int(40)
