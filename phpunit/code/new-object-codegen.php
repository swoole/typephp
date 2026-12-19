<?php

class KnownNewObjectCodegen
{
    public int $value = 0;
}

class EmptyArrayDefaultCodegen
{
    public array $values = [];
}

class RuntimeArrayDefaultCodegen
{
    public int $scalar = 7;
    public array $values = [1];
    public array $labels = ['default'];
}

class ScalarExpressionDefaultCodegen
{
    public int $integer = 20 + 3;
    public string $string = 'type' . 'php';
}

class ScalarConstantDefaultCodegen
{
    private const VALUE = 23;

    public int $integer = self::VALUE;
}

enum EnumPropertyDefaultCaseCodegen
{
    case First;
}

class EnumPropertyDefaultCodegen
{
    public EnumPropertyDefaultCaseCodegen $value = EnumPropertyDefaultCaseCodegen::First;
}

class HookOnlyDefaultCodegen
{
    public string $value {
        get => $this->value;
        set => $value;
    }
}

class GetterOnlyDefaultCodegen
{
    public string $value {
        get => 'computed';
    }
}

class AsymmetricOnlyDefaultCodegen
{
    public private(set) int $value = 0;
}

function createKnownObjects(int $count): void
{
    for ($i = 0; $i < $count; ++$i) {
        $object = new KnownNewObjectCodegen();
    }
}

function createRuntimeObject(): object
{
    return new RuntimeProvidedObjectCodegen();
}

function main(): void
{
}

class PromotedRowCodegen
{
    public function __construct(public int $number, public string $label = '') {}
}

class ExtendedRowCodegen extends PromotedRowCodegen {}

class CustomRowCodegen
{
    public function __construct(public int $number) {
        ++$this->number;
    }
}

function buildRowsCodegen(array $labels): void
{
    $rows = std::map<string, PromotedRowCodegen>();
    foreach ($labels as $i => $label) {
        $key = 'key:' . (string)$label;
        $rows[$key] = new PromotedRowCodegen((int)$i, (string)$label);
    }
    $sum = 0;
    $sum += $rows['key:a']->number;
    $default = new PromotedRowCodegen(1);
    $named = new PromotedRowCodegen(label: 'test', number: 2);
    $child = new ExtendedRowCodegen(3, 'test');
    $custom = new CustomRowCodegen(4);
}

function importRowsCodegen(array $rows, mixed $id): void
{
    $index = std::map<int, PromotedRowCodegen>();
    $index[0] = $rows[$id];
    $index[1] = $rows[1];
    $index[2] = $rows['id'];
}
