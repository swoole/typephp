<?php

interface LocalLimit
{
    public const LIMIT = 103;
}

class LocalCopy
{
    public int $number = 1;
    public function __clone(): void { $this->number++; }
}

function replaceText(string &$text): string
{
    $text = 'changed';
    return 'new';
}

function localExpressions(string $text, int $offset): void
{
    $limit = LocalLimit::LIMIT;
    $item = new LocalCopy();
    $copy = clone $item;
    $values = [$offset % 11, 1, 4];
    $labels = [2, 4, 6];
    array_multisort($values, $labels);
    $count = iterator_count(new ArrayIterator($labels));
    $first = strlen(reset($labels));
    $size = strlen(substr_replace($text, '-' . $offset, $offset, 3));
    $changed = strlen(substr_replace($text, replaceText($text), 1, 3));
    $mixed = [$offset, 'text'];
    $shared = std::any($offset);
    $ref = [&$shared, 1, 4];
}
