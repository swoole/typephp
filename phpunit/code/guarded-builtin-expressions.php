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

function guardedCollectionQueries(array $rows, int $n, string $text): void {
    $stack = new SplStack();
    $stack->push($n);
    $total = 0;
    while (!$stack->isEmpty()) {
        $total += $stack->pop();
    }
    $length = strlen(...);
    $size = $length($text);
    $first = strtok($text, ',');
    $second = strtok(';');
    $sum = array_sum(array_column($rows, 'score'));
    $selected = count(array_filter($rows, fn($item) => $item > $n));
    $reduced = array_reduce($rows, fn($carry, $item) => $carry + $item + $n, 0);
    $matches = array_keys($rows, $n, true);
    $loose = array_keys($rows, 1, false);
    $bytes = strlen(substr_replace($text, (string)($n & 7), 1, 2));
    $map = new WeakMap();
    $key = new stdClass();
    $map[$key] = $total;
    $value = $map[$key];
}

function ordinaryCollectionQueries(array $rows, mixed $separator, string $text): void {
    $first = strtok($text, $separator);
    $indexed = array_sum(array_column($rows, 'score', 'id'));
    $selected = count(array_filter($rows, fn($item) => strlen($item) > 0));
    $typed = count(array_filter($rows, fn(int $item) => $item > 0));
    $reduced = array_reduce($rows, fn($carry, $item) => $carry + strlen($item), 0);
    $matches = array_keys($rows, $separator, false);
    $bytes = strlen(substr_replace($text, (string)$separator, 1, 2));
    $length = strlen(...);
    $length = strtoupper(...);
    $result = $length($text);
}
