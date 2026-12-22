<?php
function pureProduct($n) {
    if ($n <= 1) { return 1; }
    return $n * pureProduct($n - 1);
}
function observedProduct($n) {
    echo $n;
    if ($n <= 1) { return 1; }
    return $n * observedProduct($n - 1);
}
function totalValues(array $values): int {
    $sum = 0;
    foreach ($values as $key => $value) { $sum += $value; }
    return $sum;
}
function totalWithSideEffects(array $values): int {
    $sum = 0;
    foreach ($values as $key => $value) { $sum += $value; echo $key; }
    return $sum;
}
function localCalls(bool $choose): void {
    $name = 'strlen';
    if ($choose) { $name = 'strtoupper'; }
    echo $name('value');
    for ($i = 0; $i < 5; $i++) {
        $local = function ($x) { return $x + 2; };
        echo $local($i);
        $escaped = function ($x) { return $x + 1; };
    }
    echo $escaped(7);
}
function maybeThrow(bool $flag): void {
    try {
        if ($flag) { throw new Exception('conditional'); }
    } catch (Exception $error) { echo $error->getMessage(); }
}
function throwHere(): void {
    try { throw new Exception('local'); }
    catch (Exception $error) { echo $error->getMessage(); }
}
