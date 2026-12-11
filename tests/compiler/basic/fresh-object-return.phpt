--TEST--
Fresh object and Closure returns preserve checks, captures, reference commits and finally lifetimes
--FILE--
<?php
namespace FreshReturn {

interface Marker {}
class Product implements Marker {}
final class Child extends Product {}
final class Closure {}

function child(): Product { return new Child(); }
function marker(): Marker { return new Product(); }
function nullable(bool $present): ?Product
{
    if ($present) { return new Product(); }
    return null;
}
function dynamic(string $class): Product { return new $class(); }
function closure(int $value): \Closure
{
    return function () use ($value): int { return ++$value; };
}
function arrow(int $value): \Closure { return fn (): int => $value + 1; }
function composite(int $value): \Closure|Marker { return fn (): int => $value; }

final class ReferenceProduct
{
    public function __construct(mixed &$value) { $value = 41; }
}
function reference(int &$value): ReferenceProduct { return new ReferenceProduct($value); }
final class ThrowingProduct
{
    public function __construct(mixed &$value)
    {
        $value = 19;
        throw new \RuntimeException('constructor');
    }
}
function throwing(int &$value): ThrowingProduct { return new ThrowingProduct($value); }

final class TrackedProduct
{
    public function __construct(public string $name) {}
    public function __destruct() { echo 'destroy:', $this->name, "\n"; }
}
function tracked(): TrackedProduct
{
    try {
        return new TrackedProduct('result');
    } finally {
        echo "finally\n";
    }
}
function captured(object $value): \Closure { return fn (): object => $value; }
function item(array $values): object { return $values[0]; }
function property(object $box): object { return $box->value; }

function run(): void
{
    var_dump(child() instanceof Child, marker() instanceof Marker);
    var_dump(nullable(false), nullable(true) instanceof Product);
    var_dump(dynamic(Child::class) instanceof Child);
    try { dynamic(Closure::class); } catch (\TypeError $error) { echo "wrong class\n"; }
    $fn = closure(7);
    var_dump($fn(), $fn(), arrow(9)(), composite(13)());
    $value = 1;
    reference($value);
    var_dump($value);
    try { throwing($value); } catch (\RuntimeException $error) { echo $error->getMessage(), "\n"; }
    var_dump($value);
    $product = tracked();
    echo "received\n";
    unset($product);
    $target = new TrackedProduct('capture');
    $weak = \WeakReference::create($target);
    $read = captured($target);
    unset($target);
    var_dump($weak->get() === $read());
    unset($read);
    var_dump($weak->get());
    $values = [new Product()];
    $box = new \stdClass();
    $box->value = $values[0];
    var_dump(item($values) === $values[0], property($box) === $values[0]);
}
}
namespace {
    function main(): void { \FreshReturn\run(); }
}
?>
--EXPECT--
bool(true)
bool(true)
NULL
bool(true)
bool(true)
wrong class
int(8)
int(8)
int(10)
int(13)
int(41)
constructor
int(19)
finally
received
destroy:result
bool(true)
destroy:capture
NULL
bool(true)
bool(true)
