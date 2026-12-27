--TEST--
Std\FiberGenerator supports imported and fully qualified exact return types without a global alias
--FILE--
<?php
use Std\FiberGenerator;

function exact_fiber_generator(): FiberGenerator
{
    yield 1;
    return 2;
}

function main(): void
{
    $generator = exact_fiber_generator();
    var_dump(get_class($generator));
    var_dump($generator instanceof \Std\FiberGenerator);
    var_dump(class_exists('FiberGenerator', false));
    $make = function (): \Std\FiberGenerator { yield 3; };
    var_dump(get_class($make()));
    var_dump($generator->current());
    $generator->next();
    var_dump($generator->getReturn());
}
?>
--EXPECT--
string(18) "Std\FiberGenerator"
bool(true)
bool(false)
string(18) "Std\FiberGenerator"
int(1)
int(2)
