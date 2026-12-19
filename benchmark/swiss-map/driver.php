<?php
function reportTime(string $op, int $start, int $sum): void
{
    $elapsed = hrtime(true) - $start;
    echo $op, ' ', $elapsed, ' ', $sum, "\n";
}

function keyNumber(int $i, string $kind): int
{
    if ($kind === 'packed') {
        return $i;
    }
    // Invertible on 31 bits. Mix upper bits into the low bits used by Zend
    // so the sparse case also exercises collisions in a power-of-two table.
    $x = (($i ^ ($i >> 16)) * 73244475) & 2147483647;
    $x = (($x ^ ($x >> 16)) * 73244475) & 2147483647;
    return $x ^ ($x >> 16);
}

function main(int $argc, array $argv): void
{
    $kind = (string)$argv[1];
    $n = (int)$argv[2];
    $reps = (int)$argv[3];
    $keys = [];
    $source = [];
    $queries = [];
    $missing = [];
    for ($i = 0; $i < $n; ++$i) {
        $id = keyNumber($i, $kind);
        $p = ($i * 40503 + 17) & ($n - 1);
        $query = keyNumber($p, $kind);
        $absent = keyNumber($p + $n, $kind);
        if ($kind === 'string') {
            $name = 'session:user:' . $id;
            $keys[] = $name;
            $source[$name] = $i + 1;
            $queries[] = 'session:user:' . $query;
            $missing[] = 'session:user:' . $absent;
        } else {
            $keys[] = $id;
            $source[$id] = $i + 1;
            $queries[] = $query;
            $missing[] = $absent;
        }
    }
    if ($kind === 'string') {
        runString($keys, $source, $queries, $missing, $reps);
    } else {
        runInt($keys, $source, $queries, $missing, $reps);
    }
}
