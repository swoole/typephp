--TEST--
Container clear respects shared iteration guards and Native Class request storage
--FILE--
<?php
#[Native]
class Registry
{
    public static std::map<string, int> $values;
    public static std::array<int, 2> $slots;
}

function empty_items(std::vector<int> $v): void
{
    $v->clear();
}

function main(): void
{
    $items = std::vector<int>([3, 7]);
    foreach ($items as $value) {
        try {
            empty_items($items);
        } catch (Error $e) {
            echo "blocked ", $value, "\n";
        }
    }
    var_dump(count($items));
    empty_items($items);
    var_dump(count($items));

    Registry::$values['id'] = 5;
    Registry::$slots[1] = 7;
    Registry::$values->clear();
    Registry::$slots->clear();
    var_dump(count(Registry::$values), count(Registry::$slots), Registry::$slots[1]);
}
?>
--EXPECT--
blocked 3
blocked 7
int(2)
int(0)
int(0)
int(2)
int(0)
