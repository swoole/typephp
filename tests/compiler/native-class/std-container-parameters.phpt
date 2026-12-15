--TEST--
Native std containers pass by typed reference through direct calls
--FILE--
<?php
#[Native]
class Foo
{
    public int $value;
}

function baz(#[StdMap(Type::String, Foo::class)] $map): void
{
    $other = new Foo();
    $other->value = $map['user']->value + 1;
    $map['user'] = $other;
}

function bar(#[StdMap(Type::String, Foo::class)] $map)
{
    echo $map['user']->value, "\n";
    baz($map);
    echo $map['user']->value, "\n";
    baz(map: $map);
}

#[Native]
class Receiver
{
    public function forward(
        #[StdMap(Type::String, Foo::class)] $map,
        #[StdVector(Foo::class)] $vector,
        #[StdArray(Foo::class, [2, 3])] $matrix,
        #[StdOrderedMap(Type::Int, Foo::class)] $ordered
    ): void {
        $vector[] = $map['user'];
        $matrix[1][2] = $vector[1];
        $ordered[4] = $matrix[1][2];
        var_dump(isset($map['missing']), isset($map['user'], $vector[1], $matrix[1][2], $ordered[4]));
        var_dump(count($map));
    }
}

function main(): void
{
    $map = std::map(Type::String, Foo::class);
    $obj = new Foo();
    $obj->value = 2009;
    $map['user'] = $obj;
    bar($map);
    $vector = std::vector(Foo::class, 1);
    $matrix = std::array(std::array(Foo::class, 3), 2);
    $ordered = std::orderedMap([4 => $obj]);
    $receiver = new Receiver();
    $receiver->forward($map, $vector, $matrix, $ordered);
    var_dump($map['user']->value, $vector[1]->value, $matrix[1][2]->value, $ordered[4]->value);
    unset($map['user'], $vector[1], $ordered[4]);
    for ($i = 0; $i < 50000; $i++) {
        $temporary = new Foo();
    }
    var_dump($matrix[1][2]->value);
}
?>
--EXPECT--
2009
2010
bool(false)
bool(true)
int(1)
int(2011)
int(2011)
int(2011)
int(2011)
int(2011)
