--TEST--
Native class: scalar construction keeps default values, argument exceptions and enclosing constructor failures
--FILE--
<?php
#[Native]
class ScalarPoint
{
    public int $zero;
    public int $offset = 9;
    public float $weight = 1.5;
    public bool $enabled = false;

    public function __construct(public int $x, bool $enabled = true)
    {
        $this->weight = $x;
        $this->enabled = $enabled;
    }
}

#[Native]
class ScalarOwner
{
    public ScalarPoint $point;

    public function __construct(int $value)
    {
        $this->point = new ScalarPoint($value);
        if ($value < 0) {
            global $savedOwner;
            $savedOwner = $this;
            throw new RuntimeException('owner failed');
        }
    }
}

function nextScalar(int $x): int
{
    if ($x < 0) {
        throw new RuntimeException('argument failed');
    }
    return $x;
}

function scalarFactory(int $x): ScalarPoint
{
    return new ScalarPoint($x, false);
}

function localSum(int $x): int
{
    $point = new ScalarPoint($x);
    $sum = $point->x + $point->zero + $point->offset;
    return $sum;
}

function main(): void
{
    global $savedOwner;
    var_dump(localSum(4));
    $p = new ScalarPoint(7);
    var_dump($p->zero, $p->offset, $p->weight, $p->enabled);
    $saved = scalarFactory(12);
    try {
        $saved = new ScalarPoint(nextScalar(-1));
    } catch (RuntimeException $error) {
        echo $error->getMessage(), "\n";
    }
    try {
        $owner = new ScalarOwner(-2);
    } catch (RuntimeException $error) {
        echo $error->getMessage(), "\n";
    }
    for ($i = 0; $i < 100000; $i++) {
        $last = scalarFactory($i);
    }
    var_dump($saved->x, $saved->enabled, $savedOwner->point->x, $last->x);
}
?>
--EXPECT--
int(13)
int(0)
int(9)
float(7)
bool(true)
argument failed
owner failed
int(12)
bool(false)
int(-2)
int(99999)
