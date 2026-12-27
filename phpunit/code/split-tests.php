<?php
declare(strict_types=1);

function tokenChecks(array $values): int
{
    $hits = 0;
    foreach ($values as $text) {
        if (explode(':', $text, 2)[0] === 'a') { ++$hits; }
        if ((explode(':', $text, 2)[1] ?? '') !== '') { ++$hits; }
        if (isset(explode(':', $text, -2)[1])) { ++$hits; }
        if (!empty(explode(':', $text)[2])) { ++$hits; }
    }
    return $hits;
}

function tokenEffects(array $values, int $limit, int $index): int
{
    $hits = 0;
    foreach ($values as $text) {
        if (explode(':', $text)[1] === 'a') { ++$hits; }
        if (explode(':', $text, -1)[0] === 'a') { ++$hits; }
        if (isset(explode(':', $text, $limit)[1])) { ++$hits; }
        if (empty(explode('', $text)[0])) { ++$hits; }
        if ((explode(':', $text)[$index++] ?? '') === '') { ++$hits; }
        if (explode(':', trim($text))[0] === 'x') { ++$hits; }
        if ((explode(':', $text)[1] ?? trim($text)) === 'x') { ++$hits; }
    }
    return $hits;
}
