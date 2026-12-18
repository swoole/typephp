--TEST--
Direct calls and matching callback branches preserve reference parameters
--FILE--
<?php
function check(bool $ok): void {
    $n = 1;
    (function (int &$i) { $i++; })($n);
    $a = function (int &$i) { $i++; };
    ($ok ? $a : $a)($n);
    $cb = match ($ok) {
        true => function (int &$x) { $x++; },
        false => function (int &$y) { $y++; }
    };
    $cb($n);
    if ($ok) {
        $other = function (int &$x) { $x++; };
    } else {
        $other = function (int &$y) { $y++; };
    }
    $other($n);
    if ($ok) {
        $dynamic = function (&$i) { $i++; };
    } else {
        $dynamic = function (int &$i) { $i++; };
    }
    $dynamic($n);
    var_dump($n);
}
function apply(std::func<(int): int> $fn): int { return $fn(3); }
function main(): void {
    check(true);
    check(false);
    var_dump(apply(function (int $x) { $v = 23; return $v; }));
}
?>
--EXPECT--
int(6)
int(6)
int(23)
