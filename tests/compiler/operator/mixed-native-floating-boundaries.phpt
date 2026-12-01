--TEST--
Mixed double arithmetic with native integer RHS preserves NaN, infinities and signed zero
--INI--
precision=17
serialize_precision=-1
--FILE--
<?php
function mixedFloatingBoundary(mixed $value, int $right): void {
    var_dump($value + $right, $value - $right, $value * $right);
}
function main(): void {
    foreach ([NAN, INF, -INF, -0.0] as $value) {
        foreach ([-1, 0, 1] as $right) { mixedFloatingBoundary($value, $right); }
    }
}
?>
--EXPECT--
float(NAN)
float(NAN)
float(NAN)
float(NAN)
float(NAN)
float(NAN)
float(NAN)
float(NAN)
float(NAN)
float(INF)
float(INF)
float(-INF)
float(INF)
float(INF)
float(NAN)
float(INF)
float(INF)
float(INF)
float(-INF)
float(-INF)
float(INF)
float(-INF)
float(-INF)
float(NAN)
float(-INF)
float(-INF)
float(-INF)
float(-1)
float(1)
float(0)
float(0)
float(-0)
float(-0)
float(1)
float(-1)
float(-0)
