--TEST--
Counting class metadata handles aliases, inherited interfaces and autoload misses
--FILE--
<?php
interface CountRoot {}
interface CountLeaf extends CountRoot {}
class CountBase implements CountRoot {}
class CountMiddle extends CountBase implements CountLeaf {}
class CountChild extends CountMiddle {}

function inspectCounts(array $classes): void {
    for ($i = 0; $i < count($classes); ++$i) {
        $class = $classes[$i];
        echo count(class_parents($class)), '/', count(class_implements($class)), "\n";
    }
}

function main(): void {
    class_alias(CountChild::class, 'CountAlias');
    spl_autoload_register(function (string $name): void {
        echo 'load ', $name, "\n";
        if ($name === 'LateChild') {
            class_alias(CountChild::class, $name);
            return;
        }
        if ($name === 'NoSuchChild') {
            return;
        }
        throw new RuntimeException('no class');
    });
    inspectCounts([CountChild::class, CountBase::class, new CountMiddle(), CountLeaf::class,
        'CountAlias', '\countchild', 'LateChild', 'LateChild']);
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo str_contains($message, 'NoSuchChild') ? "warning\n" : "unexpected\n";
        return true;
    });
    for ($i = 0; $i < 2; ++$i) {
        $name = 'MissingChild';
        try {
            echo count(class_implements($name));
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
    for ($i = 0; $i < 2; ++$i) {
        $name = 'NoSuchChild';
        try {
            echo count(class_parents($name));
        } catch (TypeError $e) {
            echo "invalid count\n";
        }
    }
    restore_error_handler();
}
?>
--EXPECT--
2/2
0/1
1/2
0/1
2/2
2/2
load LateChild
2/2
2/2
load MissingChild
no class
load MissingChild
no class
load NoSuchChild
warning
invalid count
load NoSuchChild
warning
invalid count
