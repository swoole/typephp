--TEST--
Native match dispatch preserves strict scalar identity, effects and default handling
--FILE--
<?php
final class Labels
{
    public const ZERO = 0;
    public const TWO = 2;
    public static int $counter = 0;
}

function integerMatch(int $value): string
{
    return match ($value & 7) {
        default => 'default',
        Labels::ZERO, 1 => 'small',
        Labels::TWO => 'two',
        3, 4 => 'large',
    };
}

function floatCondition(array &$events): float
{
    $events[] = 'float';
    return 2.0;
}

function boolCondition(array &$events): bool
{
    $events[] = 'bool';
    return true;
}

function strictInteger(int $value, array &$events): string
{
    return match ($value) {
        match (true) { true => floatCondition($events) } => 'float',
        boolCondition($events) => 'bool',
        2 => 'int',
        default => 'default',
    };
}

function strictFloat(float $value): string
{
    return match ($value + 0.0) { 2 => 'int', true => 'bool', 2.0 => 'float', default => 'default' };
}

function strictBoolean(bool $value): string
{
    return match (!$value) { 1 => 'int', 1.0 => 'float', true => 'bool', default => 'default' };
}

function dynamicMatch(mixed $value): string
{
    return match ($value) { 2 => 'int', 2.0 => 'float', true => 'bool', '2' => 'string', default => 'default' };
}

function duplicateMatch(int $value): string
{
    return match ($value) { 2 => 'first', 2 => 'second', default => 'default' };
}

function changeSubject(int &$value): int
{
    $value = 2;
    return 2;
}

function changeSubjectDynamic(int &$value): mixed
{
    $value = 3;
    return 3;
}

function subjectReadOrder(int $value): string
{
    return match ($value) { changeSubject($value) => 'changed', default => 'wrong' };
}

function dynamicConditionReadOrder(int $value): string
{
    return match ($value) { changeSubjectDynamic($value) => 'dynamic', default => 'wrong' };
}

function main(): void
{
    for ($value = 0; $value < 8; $value++) {
        echo integerMatch($value), "\n";
    }
    $events = [];
    echo strictInteger(2, $events), ':', json_encode($events), "\n";
    echo strictFloat(2.0), ':', strictBoolean(false), "\n";
    echo dynamicMatch(2), ':', dynamicMatch(2.0), ':', dynamicMatch(true), ':', dynamicMatch('2'), "\n";
    echo duplicateMatch(2), "\n";
    echo subjectReadOrder(1), ':', dynamicConditionReadOrder(1), "\n";
    $value = 0;
    echo match ($value++) { 0 => $value, 1 => -1 }, ':', $value, "\n";
    echo match (Labels::$counter++) { 0 => Labels::$counter, 1 => -1 }, ':', Labels::$counter, "\n";
    echo match (2) { 1 => throw new RuntimeException('unreachable'), 2 => 'lazy' }, "\n";
    try {
        echo match (3) { 1 => 'one', 2 => 'two' };
    } catch (UnhandledMatchError $error) {
        echo "unhandled\n";
    }
    echo json_encode(match (2) { 1 => [1], 2 => [2], default => [] }), "\n";
}
?>
--EXPECT--
small
small
two
large
large
default
default
default
int:["float","bool"]
float:bool
int:float:bool:string
first
changed:dynamic
1:1
1:1
lazy
unhandled
[2]
