--TEST--
Native class: select a Native element by returning foreach candidate from a nullable helper
--FILE--
<?php

#[Native]
final class NullableSelectionItem
{
    public int $value = 1;

    public function __construct(int $value)
    {
        $this->value = $value;
    }

    public function doubled(): int
    {
        return $this->value * 2;
    }
}

function findItem(std::vector<NullableSelectionItem> $items, int $target): ?NullableSelectionItem
{
    foreach ($items as $candidate) {
        if ($candidate->value === $target) {
            return $candidate;
        }
    }
    return null;
}

function main(): void
{
    $items = std::vector<NullableSelectionItem>();
    $items[] = new NullableSelectionItem(3);
    $items[] = new NullableSelectionItem(7);

    $found = findItem($items, 7);
    echo $found->doubled(), "\n";
    $missing = findItem($items, 9);
    echo $missing === null ? 'missing' : 'found', "\n";
}
?>
--EXPECT--
14
missing
