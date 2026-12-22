<?php

function scalarLeaf($left, $right) { return $left + $right; }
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
function main(): void {}
