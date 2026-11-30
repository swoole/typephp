--TEST--
Typed integer property value snapshots preserve callbacks, hooks and initialization errors
--FILE--
<?php
class IntegerReadBase { public int $x = 3; public int $scale = 7; }
class IntegerReadHook extends IntegerReadBase {
    public array $events = [];
    public int $x = 4 { get { $this->events[] = 'get'; return $this->x + 1; } }
}
class IntegerReadNullable { public ?int $x = null; }
class IntegerReadMissing { public readonly int $x; }
function integerMath(IntegerReadBase $value, int $offset): int { return ($value->x + $offset) * $value->scale; }
function changeInteger(IntegerReadBase $value): int { $value->x = 10; return 2; }
function orderedInteger(IntegerReadBase $value): int { return $value->x + changeInteger($value); }
function main(): void
{
    $value = new IntegerReadBase();
    echo integerMath($value, 2), ':', orderedInteger($value), ':', $value->x, "\n";
    $hook = new IntegerReadHook();
    echo integerMath($hook, 2), ':', json_encode($hook->events), "\n";
    $nullable = new IntegerReadNullable();
    var_dump($nullable->x + 1);
    $missing = new IntegerReadMissing();
    try { echo $missing->x + 1; } catch (Error $error) { echo "uninitialized\n"; }

}
?>
--EXPECT--
35:5:10
49:["get"]
int(1)
uninitialized
