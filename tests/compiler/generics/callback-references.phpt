--TEST--
Std function signatures pass typed references to closures with alias identity
--FILE--
<?php
function change(std::func<(int &, string &, bool &): int> $fn): void
{
    $id = 1;
    $name = 'Alice';
    $active = false;
    $result = $fn($id, $name, $active);
    var_dump($id, $name, $active, $result);
}

function apply_changes(std::func<(float &, array &, int): void> $fn): void
{
    $factor = 1.0;
    $items = [1];
    $fn($factor, $items, 2);
    var_dump($factor, $items[1]);
}

function forward_changes(std::func<(float&, array&, int): void> $fn): void
{
    apply_changes($fn);
}

function alias_test(std::func<(int &, int &): int> $fn): void
{
    $value = 5;
    $result = $fn($value, $value);
    var_dump($result, $value);
}

function replace_value(std::func<(mixed &): void> $fn): void
{
    $slot = std::any(5);
    $fn($slot);
    var_dump($slot);
}

function main(): void
{
    change(function (int &$id, string &$name, bool &$active): int {
        $id++;
        $name = 'Bob';
        $active = true;
        return $id;
    });
    forward_changes(function (float &$factor, array &$items, int $amount): void
    {
        $factor += 0.5;
        $items[] = $amount;
    });
    alias_test(function (int &$a, int &$b): int {
        $a += 2;
        return ++$b;
    });
    replace_value(function (mixed &$value): void { $value = 'ok'; });
}
?>
--EXPECT--
int(2)
string(3) "Bob"
bool(true)
int(2)
float(1.5)
int(2)
int(8)
int(8)
string(2) "ok"
