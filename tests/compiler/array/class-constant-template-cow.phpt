--TEST--
Class constant array templates retain lexical bindings, late binding and nested COW
--FILE--
<?php
trait BoxDefaults {
    public static function dimensions(): array {
        return [self::KEY => [self::UNIT, -1], 'owner' => self::class];
    }
    public static function units(): array { return [self::UNIT]; }
}
class SmallBox {
    use BoxDefaults;
    public const KEY = 'size';
    public const UNIT = 16;
    public static function late(): array { return [static::UNIT]; }
}
class LargeBox extends SmallBox {
    use BoxDefaults;
    public const KEY = 'extent';
    public const UNIT = 32;
}
function nestedKey(): int {
    $styles = ['box' => [SmallBox::KEY => SmallBox::UNIT]];
    return $styles['box']['size'];
}
function main(): void {
    $first = SmallBox::dimensions();
    $copy = SmallBox::dimensions();
    $first['size'][0] = 7;
    $ref =& $first['size'][1];
    $ref = 9;
    echo json_encode([$first, $copy, SmallBox::dimensions()]), "\n";
    echo json_encode([LargeBox::dimensions(), SmallBox::dimensions()]), "\n";
    echo json_encode([LargeBox::units(), SmallBox::units(), LargeBox::units()]), "\n";
    echo json_encode([SmallBox::late(), LargeBox::late(), nestedKey()]), "\n";
}
?>
--EXPECT--
[{"size":[7,9],"owner":"SmallBox"},{"size":[16,-1],"owner":"SmallBox"},{"size":[16,-1],"owner":"SmallBox"}]
[{"extent":[32,-1],"owner":"LargeBox"},{"size":[16,-1],"owner":"SmallBox"}]
[[32],[16],[32]]
[[16],[32],16]
