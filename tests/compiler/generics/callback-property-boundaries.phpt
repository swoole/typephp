--TEST--
Empty callback properties copy the empty state and external writes still require a matching signature
--FILE--
<?php
class EdgeBox
{
    public std::func<(int): int> $handler;
    public static std::func<(int): int> $global;
}

#[Native]
class EdgeNative
{
    public std::func<(int): int> $handler;
}

function useFn(std::func<(int): int> $fn): int
{
    return $fn(3);
}

function main(): void
{
    $good = new EdgeBox();
    $empty = new EdgeBox();
    $native = new EdgeNative();
    $good->handler = fn(int $n): int => $n + 1;
    $saved = $good->handler;
    $good->handler = $empty->handler;
    var_dump(isset($good->handler));
    $good->handler = $saved;
    $good->handler = $native->handler;
    var_dump(isset($good->handler));
    $good->handler = $saved;

    // Zend static writes bypass instance handlers.
    $reflect = new ReflectionProperty(EdgeBox::class, 'global');
    $reflect->setValue(null, fn(int $n): string => '1');
    try {
        var_dump(useFn(EdgeBox::$global));
    } catch (TypeError $e) {
        echo "reflected\n";
    }
    var_dump(useFn($good->handler));
}
?>
--EXPECT--
bool(false)
bool(false)
reflected
int(4)
