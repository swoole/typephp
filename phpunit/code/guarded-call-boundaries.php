<?php

function scalarLeaf($left, $right) { return $left + $right; }
function difference($left, $right = 2) { return $right - $left; }
function integerCalls(int $i, mixed $m): array {
    return [scalarLeaf($i, 3), difference(right: 7, left: $i),
        scalarLeaf($m, 3), difference($i), difference($i++, 7)];
}
function observedLeaf($left, $right) { return scalarLeaf($left, $right); }
function failLeaf() { throw new DomainException('failure'); }
function callFailure(string $name, array $args): void {
    try { failLeaf(); } catch (DomainException $e) {}
    try { failLeaf(); echo 'never'; } catch (DomainException $e) {}
    try { $name(); } catch (DomainException $e) {}
    try { call_user_func_array('failLeaf', $args); } catch (DomainException $e) {}
    echo call_user_func_array('scalarLeaf', $args);
    echo call_user_func_array('observedLeaf', $args);
    echo call_user_func_array($name, $args);
}
function typedLeaf(int $v): int { return $v - 2; }
function callbackChoices(int $i): void {
    $fn = $i ? 'typedLeaf' : 'failLeaf';
    echo call_user_func_array($fn, [$i + 1]);
    echo call_user_func_array($fn, ['v' => $i]);
    echo call_user_func_array($fn, [++$i]);
}
function main(): void {}
