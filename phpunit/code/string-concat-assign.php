<?php

function stringConcatAssignCodegen(string $suffix): string
{
    $value = '';
    $value .= 'hello';
    $value .= ', ' . $suffix;
    $result = ($value .= $value);
    return $result;
}

function mixedConcatAssignCodegen(mixed $buffer, mixed $part): mixed
{
    $buffer .= $part;
    $buffer .= '[' . $part . ']';
    $buffer .= "$part!";
    $buffer .= $buffer;
    $buffer .= trim($part);
    return $buffer;
}

function appendComputedCodegen(mixed $out, mixed $row, int $index): mixed
{
    $out .= $row->name;
    $out .= $row[$index];
    $out .= '[' . trim($row['name']) . ']';
    return $out;
}
