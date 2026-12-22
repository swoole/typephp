--TEST--
Dynamic instanceof resolves each receiver, supports aliases after misses and never invokes autoload
--FILE--
<?php
interface CacheMarker {}
class CacheParent {}
class CacheChild extends CacheParent implements CacheMarker {}
function checkNames(object $first, object $second): void {
    $names = ['CacheChild', 'CacheParent', 'CacheChild', 'CacheMarker', 'CacheParent',
              'cachechild', '\\CacheMarker', 'UnknownClass', 'LateAlias', 'LateAlias'];
    for ($i = 0; $i < count($names); ++$i) {
        $name = (string) $names[$i];
        if ($i === 9) {
            class_alias(CacheChild::class, 'LateAlias');
        }
        echo ($first instanceof $name ? 1 : 0), ($second instanceof $name ? 1 : 0), "\n";
    }
}
function alternate(mixed $obj): void {
    for ($i = 0; $i < 4; $i++) {
        $name = $i % 2 === 0 ? 'CacheParent' : 'CacheMarker';
        echo ($obj instanceof $name ? 1 : 0);
        $obj = new CacheParent();
    }
    echo "\n";
}
function main(): void {
    spl_autoload_register(function (string $class) { echo "autoload ", $class, "\n"; });
    checkNames(new CacheChild(), new CacheParent());
    alternate(new CacheChild());
}
?>
--EXPECT--
10
11
10
10
11
10
10
00
00
10
1010
