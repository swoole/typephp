--TEST--
Computed property names and erased receivers enforce the declared callback signature at write time
--FILE--
<?php
class BaseHandler
{
    public std::func<(int): int> $callback;
    public static std::func<(int): int> $slot;
    public Closure $other;
    private std::func<(): string> $privateHandler;

    public function label(): string
    {
        $this->privateHandler = fn(): string => 'ok';
        return ($this->privateHandler)();
    }
}

class ChildHandler extends BaseHandler {}

function tryWrite(object $obj, string $name, string $slot, Closure $bad): void
{
    try { $obj->$name = $bad; } catch (TypeError $e) { echo "name\n"; }
    try { $obj->callback = $bad; } catch (TypeError $e) { echo "object\n"; }
    try { ChildHandler::$$slot = $bad; } catch (TypeError $e) { echo "static\n"; }
    $obj->other = $bad;
}

function main(): void
{
    $handler = new ChildHandler();
    $name = 'callback';
    $handler->$name = fn(int $n): int => $n + 1;
    ChildHandler::$slot = $handler->callback;
    tryWrite($handler, $name, 'slot', fn(string $s): int => strlen($s));
    var_dump(($handler->callback)(1), (ChildHandler::$slot)(2), ($handler->other)('test'), $handler->label());
}
?>
--EXPECT--
name
object
static
int(2)
int(3)
int(4)
string(2) "ok"
