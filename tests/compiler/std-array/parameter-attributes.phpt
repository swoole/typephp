--TEST--
Generic fixed array parameters restore checked fixed-shape containers
--FILE--
<?php

class ArrayAnnotationUser
{
    public function __construct(public int $id) {}
}

function update_matrix(std::array<int, [2, 3]> $matrix): void
{
    $matrix[1][2] = 42;
    echo count($matrix), ':', count($matrix[0]), ':', $matrix[1][2], "\n";
}

function update_line(std::array<int, 2> $line): void
{
    $line[1] = 9;
}

function read_user(std::array<ArrayAnnotationUser, 2> $users): void
{
    echo $users[1]->id, "\n";
}

function dynamic_input($value) { return $value; }

function main(): void
{
    $matrix = std::array<int, [2, 3]>();
    update_matrix($matrix);
    var_dump($matrix[1][2]);

    $line = std::array<int, 2>();
    update_line($line);
    var_dump($line[1]);

    $users = std::array<ArrayAnnotationUser, 2>();
    $users[1] = new ArrayAnnotationUser(7);
    read_user($users);

    $wrongShape = std::array<int, [3, 2]>();
    try {
        update_matrix(dynamic_input($wrongShape));
    } catch (TypeError $error) {
        echo "wrong shape\n";
    }

    try {
        update_matrix(dynamic_input([[], []]));
    } catch (TypeError $error) {
        echo "not a container\n";
    }
}
?>
--EXPECT--
2:3:42
int(42)
int(9)
7
wrong shape
not a container
