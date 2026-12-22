--TEST--
Loop class constants check canonical names, aliases, scope and missing constants on every miss
--FILE--
<?php
class FirstCode { public const CODE = 3; }
class SecondCode { public const CODE = 7; }
class ChildCode extends FirstCode {}
class PrivateCode { private const CODE = 42; }
class MissingCode {}
function readCodes(array $names): void {
    foreach ($names as $name) {
        $class = (string) $name;
        try {
            echo $class::CODE, "\n";
        } catch (Error $e) {
            echo "error\n";
        }
    }
}
function main(): void {
    class_alias(SecondCode::class, 'OtherCode');
    readCodes([FirstCode::class, SecondCode::class, FirstCode::class, PrivateCode::class,
        MissingCode::class, 'OtherCode', 'firstcode', ChildCode::class, SecondCode::class, FirstCode::class]);
}
?>
--EXPECT--
3
7
3
error
error
7
3
3
7
3
