--TEST--
Static calls through an instance preserve overrides, called scope and exceptions
--FILE--
<?php
class InstanceBase {
    public static function label(): string { return static::class; }
    public static function fail(): int { throw new RuntimeException("fail"); }
}
class InstanceChild extends InstanceBase {
    public static function label(): string { return "child"; }
}
class InstanceInherited extends InstanceBase {}
function labelOf(InstanceBase $value): string {
    return $value::label();
}
function main(): void {
    $base = new InstanceBase();
    $child = new InstanceChild();
    $inherited = new InstanceInherited();
    echo $base::label(), "\n", $child::label(), "\n", $inherited::label(), "\n";
    echo labelOf($base), "\n", labelOf($child), "\n", labelOf($inherited), "\n";
    try { $base::fail(); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
}
?>
--EXPECT--
InstanceBase
child
InstanceInherited
InstanceBase
child
InstanceInherited
fail
