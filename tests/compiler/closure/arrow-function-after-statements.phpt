--TEST--
Arrow function bodies emit pending after-statements before returning
--FILE--
<?php

class ArrowAfterCounter
{
    public int $count = 1;
}

function arrow_after_inc_ref(int &$value): int
{
    $value += 5;
    return $value;
}

function arrow_after_noop(): void
{
}

function main(): void
{
    $compiledBox = new ArrowAfterCounter();
    $compiledInc = fn (): int => $compiledBox->count++;
    $compiledList = [$compiledInc];
    var_dump($compiledList[0](), $compiledBox->count);

    $localBox = new ArrowAfterCounter();
    $localInc = fn (): int => $localBox->count++;
    var_dump($localInc(), $localBox->count);

    $refBox = new ArrowAfterCounter();
    $refFn = fn (): int => arrow_after_inc_ref($refBox->count);
    $refList = [$refFn];
    var_dump($refList[0](), $refBox->count);

    $beforeLevel = error_reporting();
    $items = [];
    $suppressVar = fn (): mixed => @$items['missing'];
    $suppressChecked = fn (): int => @$items['missing'];
    $suppressScalar = fn (int $x): int => @intdiv($x, 2);
    $suppressVoid = fn () => @arrow_after_noop();
    $callbacks = [$suppressVar, $suppressChecked, $suppressScalar, $suppressVoid];

    var_dump($callbacks[0](), error_reporting() === $beforeLevel);
    try {
        $callbacks[1]();
        echo "unexpected\n";
    } catch (TypeError $error) {
        var_dump('type-error', error_reporting() === $beforeLevel);
    }
    var_dump($callbacks[2](9), error_reporting() === $beforeLevel);
    var_dump($callbacks[3](), error_reporting() === $beforeLevel);
}
?>
--EXPECT--
int(1)
int(2)
int(1)
int(2)
int(6)
int(6)
NULL
bool(true)
string(10) "type-error"
bool(true)
int(4)
bool(true)
NULL
bool(true)
