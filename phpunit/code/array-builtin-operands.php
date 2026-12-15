<?php

function arrayBuiltinOperands(array $left, mixed $value, int $index): array
{
    $out = [];
    $out[] = array_merge($left, $value['items']);
    $out[] = array_merge($value, ['enabled' => true]);
    $out[] = array_slice($value, $index, -1);
    $out[] = array_reverse($value->list);
    return $out;
}

function literalPair(): array
{
    $a = ['name' => 'a', 5 => 1];
    $b = ['name' => 'b', 9 => 2];
    return array_merge($a, $b);
}

function changingPair(int $value): array
{
    $a = ['a' => 1];
    $b = ['b' => 2];
    $a['a'] = $value;
    return array_merge($a, $b);
}

function ordinaryArrayCalls(mixed $source, int $i): array
{
    $out = [];
    $out[] = array_slice($source, $i++);
    $out[] = array_slice($source->list, $i);
    $out[] = array_slice($source, 1, null, true);
    $out[] = array_reverse($source, true);
    $out[] = array_merge($source, [$i++]);
    $out[] = array_merge(...$source);
    return $out;
}

function arrayMethods(array $input, array $more): array
{
    return [$input->slice(1, 2), $input->reverse(), $input->merge($more)];
}
