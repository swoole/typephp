<?php

#[Native]
class ValueBuffer {
    public array $items = [];
}

#[Native]
class ValueLabel {
    public string $name = '';
}

function loopFields(): int {
    $sum = 0;
    for ($i = 0; $i < 5; ++$i) {
        $buffer = new ValueBuffer();
        $buffer->items[0] = $i;
        $sum += $buffer->items[0];
        $label = new ValueLabel();
        $sum += strlen($label->name);
    }
    return $sum;
}

function loopUnknown(mixed $element): void {
    for ($i = 0; $i < 5; ++$i) {
        $buffer = new ValueBuffer();
        $buffer->items[] = $element;
    }
}

function loopObject(): void {
    for ($i = 0; $i < 5; ++$i) {
        $buffer = new ValueBuffer();
        $buffer->items[] = new stdClass();
    }
}

function localProduct($x, $y) { return $x * $y; }
function localSum($x, $y) { return $x + $y; }

function applyLeaf(int $x, mixed $y): void {
    $fn = localProduct(...);
    echo $fn($x, 2);
    echo $fn($x, $y);
}

function reboundLeaf(int $x): void {
    $fn = localProduct(...);
    echo $fn($x, 2);
    $fn = localSum(...);
    echo $fn($x, 2);
}

class ParentValue {
    public function value(): int { return 3; }
}

class ChildValue extends ParentValue {
    public function value(): int { return parent::value() + 2; }
    public function late(): int { return static::value(); }
}

function integerConsumers(int $i, int $j, array $a): void {
    echo number_format($i, 2);
    echo $i <=> $j;
    echo strlen($a[$i]);
    var_dump(array_flip($a));
}
