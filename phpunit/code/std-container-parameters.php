<?php

class StdParameterUser
{
    public function __construct(public int $id) {}
}

function std_parameter_vector(std::vector<int> $vec): int
{
    $vec[] = 42;
    return $vec[0];
}

function std_parameter_matrix(std::array<int, [2, 3]> $matrix): int
{
    $matrix[1][2] = 42;
    return $matrix[1][2];
}

function std_parameter_map(std::map<string, float> $map): float
{
    $map['value'] = 2.5;
    return $map['value'];
}

function forward_map(std::map<string, float> $values): float
{
    return std_parameter_map($values);
}

class StdParameterReceiver
{
    public function accept(std::orderedMap<int, StdParameterUser> $users): int
    {
        return $users[0]->id;
    }
}

function main(): void
{
    $vec = std::vector<int>();
    $vec[] = 7;
    var_dump(std_parameter_vector($vec));
    $values = std::map<string, float>();
    var_dump(forward_map($values));
}
