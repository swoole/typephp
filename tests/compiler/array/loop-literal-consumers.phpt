--TEST--
Literal choices recheck defined constants and array interpolation converts exactly once
--FILE--
<?php
class StringItem {
    public function __toString(): string {
        echo "converted\n";
        return "item";
    }
}
function main(): void {
    for ($i = 0; $i < 4; $i++) {
        if ($i === 2) {
            define('RUNTIME_OPTION', 10);
        }
        echo defined($i % 2 === 0 ? 'RUNTIME_OPTION' : 'NEVER_SET') ? 'Y' : 'N';
    }
    echo "\n";
    $a = [1];
    $a[0] = -123;
    echo bin2hex("a\0{$a[0]}!"), "\n";
    $a[0] = new StringItem();
    echo "{$a[0]}!\n";
}
?>
--EXPECT--
NNYN
61002d31323321
converted
item!
