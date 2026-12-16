<?php

function stackLocals(array $stack, mixed $value): array
{
    $out = [];
    $out[] = array_push($stack, $value, $stack);
    $out[] = array_pop($stack);
    $out[] = array_shift($stack);
    $out[] = reset($stack);
    $out[] = next($stack);
    $out[] = end($stack);
    $out[] = prev($stack);
    $out[] = current($stack);
    $out[] = key($stack);
    return $out;
}

function stackMixed(mixed $stack, string $value): void
{
    array_push($stack, $value);
    array_pop($stack);
    array_shift($stack);
}

function stackMethods(array $queue, string $item): void
{
    $queue->push($item);
    $queue->pop();
    $queue->shift();
}

function stackOrdinary(array $a, mixed $value, int $i): void
{
    array_push($a, $i++);
    array_push($a, ...$a);
    array_push($a, $value->name);
    array_pop($value->items);
    array_shift($a['nested']);
    reset($a[0]);
    current($value->items);
}

function mutateBuiltins(array $items, array $keys, mixed $callback): void
{
    array_unshift($items, $items);
    $removed = array_splice($items, -1);
    sort($items);
    array_walk($items, $callback);
    array_walk_recursive($items, $callback);
    shuffle($items);
    array_multisort($items, $keys);
    $items->unshift($keys);
    $items->splice(0, 1);
}

function mutationFallback(array $items, array $values): void
{
    array_unshift($items, ...$values);
    array_splice(array: $items, offset: 2);
    settype($items, 'array');
}
