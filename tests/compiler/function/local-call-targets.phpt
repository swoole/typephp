--TEST--
Known call targets stay local to proven paths and literal variadics detach on writes
--FILE--
<?php
class RouteOne {
    public function adjust($n) { return $n + 1; }
    public function other($n) { return $n - 1; }
}
class RouteTwo {}
function route(bool $alternate): void {
    $name = "adjust";
    $class = "RouteOne";
    $fn = "strlen";
    if ($alternate) {
        $name = "other";
        $class = "RouteTwo";
        $fn = "strtoupper";
    }
    $route = new RouteOne();
    $object = new $class();
    echo $route->$name(4), " ", get_class($object), " ", $fn("abc"), "\n";
}
function changeTail(...$args): void {
    $args[0]++;
    echo $args[0], " ", $args[1], "\n";
}
function main(): void {
    route(false);
    route(true);
    $fun = "strlen";
    $method = "adjust";
    $cls = "RouteOne";
    $target = new $cls();
    echo $fun("abcd"), " ", call_user_func("strlen", "ok"), " ", $target->$method(5), "\n";
    for ($i = 0; $i < 2; ++$i) {
        changeTail(1, "ok");
        $local = function ($value) { return $value + 1; };
        echo $local($i), "\n";
        $escape = function ($value) { return $value + 3; };
    }
    echo $escape(5), "\n";
}
?>
--EXPECT--
5 RouteOne 3
3 RouteTwo ABC
4 2 6
2 ok
1
2 ok
2
8
