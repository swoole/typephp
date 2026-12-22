--TEST--
reentrant advance during generator frame destruction cannot restart the generator
--FILE--
<?php
class GeneratorReentry
{
    public static mixed $running = null;

    public function __destruct()
    {
        gc_collect_cycles();
        try {
            self::$running->next();
        } catch (Error $e) {
            echo $e->getMessage(), "\n";
        }
    }
}

function finish(object $token): iterable
{
    yield 1;
    return 2;
}

function main(): void
{
    $g = finish(new GeneratorReentry());
    GeneratorReentry::$running = $g;
    var_dump($g->current());
    $g->next();
    var_dump($g->valid(), $g->getReturn());
    GeneratorReentry::$running = null;
}
?>
--EXPECT--
int(1)
Cannot resume an already running generator
bool(false)
int(2)
