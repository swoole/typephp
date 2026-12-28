--TEST--
Array coalescing evaluates only the selected branch and preserves falsey non-null values
--FILE--
<?php
function fallbackValue(): int
{
    echo 'fallback|';
    return 8;
}
function selectField(array $data): void
{
    for ($i = 0; $i < 4; ++$i) {
        $data['first'] = $i % 2 === 0 ? null : ($i & 2);
        $selected = $data['first'] ?? ($data['other'] ?: fallbackValue());
        echo $selected, '|';
    }
    echo "\n";
}
function main(): void
{
    selectField(['other' => 0]);
    selectField(['other' => 4]);
}
?>
--EXPECT--
fallback|8|0|fallback|8|2|
4|0|4|2|
