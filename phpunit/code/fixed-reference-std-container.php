<?php

function fixedReferenceStdContainer(): void
{
    $value = std::vector<int>();
    $closure = static function () use (&$value): void {};
    $closure();
}
