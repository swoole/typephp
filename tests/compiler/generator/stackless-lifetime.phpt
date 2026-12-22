--TEST--
generator values remain rooted across suspension and release on throw, abandonment and cyclic GC
--FILE--
<?php
class GeneratorOwner
{
    public mixed $iterator = null;
}

function objects(array $items): iterable
{
    foreach ($items as $item) {
        yield $item;
    }
}

function abandoned(bool $cycle): WeakReference
{
    $owner = new GeneratorOwner();
    $g = objects([$owner]);
    if ($cycle) {
        $owner->iterator = $g;
    }
    $g->rewind();
    gc_collect_cycles();
    var_dump($g->current() === $owner);
    return WeakReference::create($owner);
}

function main(): void
{
    $cell = std::any('before');
    $refs = objects([&$cell, &$cell]);
    $refs->rewind();
    $cell = 'after';
    var_dump($refs->current());
    $refs->next();
    var_dump($refs->current());

    $a = abandoned(false);
    var_dump($a->get() === null);
    $b = abandoned(true);
    gc_collect_cycles();
    var_dump($b->get() === null);

    $owner = new GeneratorOwner();
    $weak = WeakReference::create($owner);
    $g = objects([$owner]);
    unset($owner);
    $g->rewind();
    try {
        $g->throw(new RuntimeException('injected'));
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    var_dump($g->valid(), $g->current(), $weak->get() === null);
    try {
        $g->getReturn();
    } catch (Exception $e) {
        echo "no return\n";
    }
}
?>
--EXPECT--
string(6) "before"
string(5) "after"
bool(true)
bool(true)
bool(true)
bool(true)
injected
bool(false)
NULL
bool(true)
no return
