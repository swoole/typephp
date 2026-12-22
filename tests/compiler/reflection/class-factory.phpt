--TEST--
ReflectionClass keeps identity, class attributes and constructor fallback for enums and autoload
--FILE--
<?php
#[Attribute]
class TestMarker {}
#[TestMarker]
class MarkedType {}
class PlainType {}
enum SampleEnum { case One; }

function main(): void {
    $seen = [];
    for ($i = 0; $i < 4; ++$i) {
        $rc = new ReflectionClass(($i % 2 === 0) ? 'MarkedType' : 'PlainType');
        echo $rc->getName(), ' ', count($rc->getAttributes()), "\n";
        $seen[] = $rc;
    }
    var_dump($seen[0] === $seen[2]);
    $obj = new MarkedType();
    $ref = new ReflectionClass($obj);
    echo $ref->getAttributes()[0]->getName(), "\n";
    $enum = new ReflectionClass(SampleEnum::class);
    echo get_class($enum), ' ', $enum->getName(), "\n";
    spl_autoload_register(function (string $name): void {
        echo 'load ', $name, "\n";
        if ($name === 'LateReflection') {
            class_alias(MarkedType::class, $name);
        }
    });
    $alias = new ReflectionClass('LateReflection');
    echo $alias->getName(), "\n";
    try {
        $missing = new ReflectionClass('MissingReflection');
    } catch (ReflectionException $e) {
        echo "missing\n";
    }
}
?>
--EXPECT--
MarkedType 1
PlainType 0
MarkedType 1
PlainType 0
bool(false)
TestMarker
ReflectionClass SampleEnum
load LateReflection
MarkedType
load MissingReflection
missing
