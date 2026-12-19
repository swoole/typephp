--TEST--
An unconditional finally return overrides pending exits after evaluating their expressions once
--FILE--
<?php

function return_operand(bool $fail): int
{
    echo "operand\n";
    if ($fail) {
        throw new RuntimeException("failed");
    }
    return 1;
}

function override_return(bool $fail): int
{
    try {
        return return_operand($fail);
    } catch (RuntimeException $e) {
        echo "catch\n";
        return return_operand(false);
    } finally {
        echo "finally\n";
        return 2;
    }
}

function conditional_return(bool $override): int
{
    try {
        return return_operand(false);
    } finally {
        if ($override) {
            return 3;
        }
    }
}

function branch_return(bool $fail): int
{
    try {
        return return_operand($fail);
    } finally {
        if ($fail) {
            return 4;
        } else {
            return 5;
        }
    }
}

function main(): void
{
    var_dump(override_return(false));
    var_dump(override_return(true));
    var_dump(conditional_return(false));
    var_dump(conditional_return(true));
    var_dump(branch_return(false));
    var_dump(branch_return(true));
}
?>
--EXPECT--
operand
finally
int(2)
operand
catch
operand
finally
int(2)
operand
int(1)
operand
int(3)
operand
int(5)
operand
int(4)
