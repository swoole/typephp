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
