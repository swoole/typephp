<?php
function phpunit_wrapper_argument_move(
    mixed $value,
    string $text,
    array $items,
    object $object,
    int $count,
    &$reference,
    ...$rest,
): void {
    $reference = $text;
}

class PhpunitWrapperArgumentMoveTarget
{
    public static function visit(int &$value, int $key): void
    {
        $value += $key;
    }

    public function consume(string $value): void
    {
    }
}

function phpunit_wrapper_increment(int &$number, int $step = 1): void
{
    $number += $step;
}

function phpunit_wrapper_walk(array $values): void
{
    array_walk($values, [PhpunitWrapperArgumentMoveTarget::class, 'visit']);
}
