--TEST--
Native static calls resolve self, parent, inherited and trait methods without a Zend class
--FILE--
<?php
trait NativeOffset
{
    public static function offset(): int
    {
        return 2;
    }
}

#[Native]
class NativeBase
{
    use NativeOffset;

    protected static function adjust(int $n): int
    {
        return $n + self::offset();
    }
}

#[Native]
class NativeValue extends NativeBase
{
    public int $value;
    private static int $calls = 0;

    private static function countCall(): void
    {
        self::$calls++;
    }

    public static function create(int $value = 40): self
    {
        self::countCall();
        $result = new self();
        $result->value = parent::adjust($value);
        return $result;
    }

    public static function callCount(): int
    {
        return self::$calls;
    }
}

#[Native]
function readValue(NativeValue $obj): int
{
    return $obj->value;
}

function main(): void
{
    $object = NativeValue::create();
    var_dump($object->value);
    var_dump(readValue(NativeValue::CREATE(value: 7)));
    var_dump(NativeValue::callCount(), NativeValue::offset());
    var_dump(class_exists('NativeValue', false));
}
?>
--EXPECT--
int(42)
int(9)
int(2)
int(2)
bool(false)
