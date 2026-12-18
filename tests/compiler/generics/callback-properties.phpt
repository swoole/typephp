--TEST--
Zend and Native instance and static callback properties preserve the signature across map lookups
--FILE--
<?php
class FnObject
{
    public std::func<(string, int): bool> $check;
    public static std::func<(int &): void> $inc;

    public function export(): std::func<(string, int): bool>
    {
        return $this->check;
    }
}

#[Native]
class NativeHandler
{
    public std::func<(string, int): bool> $check;
    public static std::func<(int &): void> $inc;
}

function run(std::func<(string, int): bool> $check): bool
{
    return $check('ok', 2);
}

function main(): void
{
    $map = std::map<int, FnObject>();
    $obj = new FnObject();
    $obj->check = fn($s, $n): bool => strlen($s) === $n;
    $map[1] = $obj;
    $fn = $map[1]->check;
    var_dump($fn('x', 2), run($map[1]->check), ($map[1]->check)('abc', 3));
    $native = new NativeHandler();
    $native->check = $obj->export();
    $handlers = std::map<int, NativeHandler>();
    $handlers[1] = $native;
    var_dump(run($handlers[1]->check), ($native->check)('ok', 3));
    FnObject::$inc = function (int &$n): void { $n++; };
    NativeHandler::$inc = FnObject::$inc;
    $n = 3;
    (FnObject::$inc)($n);
    (NativeHandler::$inc)($n);
    var_dump($n);
}
?>
--EXPECT--
bool(false)
bool(true)
bool(true)
bool(true)
bool(false)
int(5)
