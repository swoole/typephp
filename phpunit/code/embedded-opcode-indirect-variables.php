<?php

namespace EmbeddedOpcodeIndirectVariables;

function compactValue(string $value): array
{
    $type = $value;
    return compact('type');
}

function extractValue(string $value): string
{
    extract(['type' => $value]);
    return $type;
}

function definedValue(string $value): string
{
    $type = $value;
    return get_defined_vars()['type'];
}

function argumentValues(string $value): array
{
    $value = 'Changed';
    return [func_num_args(), func_get_arg(0), func_get_args()];
}

function builtinValues(string $value): array
{
    return [strtolower($value), str_contains($value, 'a')];
}

function anonymousValue(array $parts): string
{
    return (new class {
        public function join(array $parts): string
        {
            return \implode('\\', $parts);
        }
    })->join($parts);
}
