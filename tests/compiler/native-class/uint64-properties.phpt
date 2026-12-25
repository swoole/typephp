--TEST--
Native class: uint64 property selects uint64_t storage while PHP expressions stay int
--FILE--
<?php

#[Native]
final class WideCounters
{
    public uint64 $value = 42;

    public function __construct(public uint64 $promoted = 7)
    {
    }

    public function assign(int $input): int
    {
        $this->value = $input;
        return $this->value;
    }

    public function promotedValue(): int
    {
        return $this->promoted;
    }

    public function sum(): int
    {
        return $this->value + $this->promoted;
    }
}

function main(): void
{
    $counters = new WideCounters();
    var_dump($counters->value, $counters->promotedValue());
    var_dump($counters->assign(100), $counters->sum());
    var_dump($counters->assign(9223372036854775807));
    $other = new WideCounters(100);
    var_dump($other->promotedValue());
}
?>
--EXPECT--
int(42)
int(7)
int(100)
int(107)
int(9223372036854775807)
int(100)
