<?php

function localDifference($a, $b) { return $a - $b; }

function useDynamicValues(object $obj, string $className, array $data): int {
    $total = 0;
    for ($i = 0; $i < 3; $i++) {
        $f = Closure::fromCallable('localDifference');
        $total += $f($i, 1);
        $total += $obj instanceof $className ? 1 : 0;
        $data['left'] = $i;
        ['left' => $x, 'right' => $y] = $data;
        $total += $x + $y;
        $total += $data[0];
        unset($data[0]);
    }
    return $total;
}

function useUnknownTarget(string $target): void {
    $callback = Closure::fromCallable($target);
    echo $callback(2, 1);
}
