--TEST--
Generic returns keep their owning box and typed-array contracts across calls
--FILE--
<?php
function words(): std::vector<string>
{
    return std::vector<string>(['hello', 'world']);
}

function forward_words(): std::vector<string>
{
    return words();
}

function same_vector(std::vector<int> $v): std::vector<int>
{
    return $v;
}

function make_map(): std::map<string, int>
{
    $map = std::map<string, int>();
    $map['k'] = 7;
    return $map;
}

function ids(): std::list<int>
{
    return std::list<int>([2, 3]);
}

function second(std::vector<string> $v): string
{
    return $v[1];
}

class Factory
{
    public static function create(bool $first): std::array<int, 2>
    {
        if ($first) {
            return std::array<int, [2]>([1, 2]);
        } else {
            return std::array<int, 2>([3, 4]);
        }
    }
}

function main(): void
{
    $words = forward_words();
    $words[] = '!';
    $map = make_map();
    $ids = ids();
    $ids[] = 8;
    $pair = Factory::create(false);
    var_dump($words[0], second($words), $words[2], $map['k'], $ids[2], $pair[1]);
    var_dump(second(std::vector<string>(['x', 'y'])));

    $source = std::vector<int>([10]);
    $direct = same_vector($source);
    $recovered = same_vector($source)->toStdVector(Type::Int);
    $copy = std::vector<int>(same_vector($source));
    $direct[0] = 20;
    $recovered[] = 30;
    var_dump($source[0], $source[1], $direct[1], $recovered[0], $copy[0], count($copy));
    $copy[0] = 40;
    var_dump($source[0]);
}
?>
--EXPECT--
string(5) "hello"
string(5) "world"
string(1) "!"
int(7)
int(8)
int(4)
string(1) "y"
int(20)
int(30)
int(30)
int(20)
int(10)
int(1)
int(20)
