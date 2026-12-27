<?php
declare(strict_types=1);

function splitLists(array $lines): void
{
    foreach ($lines as $line) {
        [$a, , $c] = explode('::', $line, -1);
        [$line, $tail] = explode(':', $line, 2);
        echo $a, $c, $line, $tail;
    }
}

function computedSplits(array $lines, string $sep, int $limit): void
{
    foreach ($lines as $line) {
        [$a, $b] = explode($sep, $line);
        [$a, $b] = explode(':', $line, $limit);
        [$a, $b] = explode(':', trim($line));
        [$a, $b] = explode(':', $line, 1);
        [$a, $b] = explode('', $line);
    }
}
