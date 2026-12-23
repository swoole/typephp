<?php

enum GuardedStatus: string {
    case Ready = 'ready';
}

class GuardedService {
    public static function id(): int { return 1; }
}

function guardedExpressions(string $name, int $i, array $a, array $b): void {
    $service = new GuardedService();
    $id = $service::id();
    $label = GuardedStatus::tryFrom($name)?->name;
    $missing = GuardedStatus::tryFrom($name)?->value === null;
    $pair = array_merge(...[$a, $b]);
    $keys = strlen(array_key_first($a)) + strlen(array_key_last($b));
    $format = sprintf('%d-%d', $i, $i + 1);
    array_walk($pair, function (&$item, $key) { $item *= 2; });
    array_walk($pair, function (&$item, $key) { $item += $key; });
}
