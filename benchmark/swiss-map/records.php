<?php

// Index records by ID, resolve them in a different order, then aggregate all values.
class UserRecord
{
    public function __construct(public int $value) {}
}

#[Native]
class NativeRecord
{
    public function __construct(public int $value) {}
}

function objectIndex(array $keys, array $queries, bool $reserve): array
{
    $start = hrtime(true);
    $map = std::map<string, UserRecord>();
    if ($reserve) {
        $map->reserve(count($keys));
    }
    foreach ($keys as $i => $key) {
        $map[(string)$key] = new UserRecord((int)$i + 1);
    }
    $built = hrtime(true);
    $hits = 0;
    foreach ($queries as $key) {
        $hits += $map[(string)$key]->value;
    }
    $read = hrtime(true);
    $total = 0;
    foreach ($map as $record) {
        $total += $record->value;
    }
    return [$built - $start, $read - $built, hrtime(true) - $read, $hits, $total, count($map)];
}

function nativeIndex(array $keys, array $queries, bool $reserve): array
{
    $start = hrtime(true);
    $map = std::map<int, NativeRecord>();
    if ($reserve) {
        $map->reserve(count($keys));
    }
    foreach ($keys as $i => $key) {
        $map[(int)$key] = new NativeRecord((int)$i + 1);
    }
    $built = hrtime(true);
    $hits = 0;
    foreach ($queries as $key) {
        $hits += $map[(int)$key]->value;
    }
    $read = hrtime(true);
    $total = 0;
    foreach ($map as $record) {
        $total += $record->value;
    }
    return [$built - $start, $read - $built, hrtime(true) - $read, $hits, $total, count($map)];
}

function mixedIndex(array $keys, array $queries, bool $reserve): array
{
    $start = hrtime(true);
    $map = std::map<string, any>();
    if ($reserve) {
        $map->reserve(count($keys));
    }
    foreach ($keys as $i => $key) {
        $value = (int)$i + 1;
        if ($value % 2 === 0) {
            $map[(string)$key] = (string)$value;
        } else {
            $map[(string)$key] = $value;
        }
    }
    $built = hrtime(true);
    $hits = 0;
    foreach ($queries as $key) {
        $hits += (int)$map[(string)$key];
    }
    $read = hrtime(true);
    $total = 0;
    foreach ($map as $valueRead) {
        $total += (int)$valueRead;
    }
    return [$built - $start, $read - $built, hrtime(true) - $read, $hits, $total, count($map)];
}

function main(int $argc, array $argv): void
{
    $kind = (string)$argv[1];
    $n = (int)$argv[2];
    $reps = (int)$argv[3];
    $reserve = (int)$argv[4] === 1;
    $keys = [];
    $queries = [];
    for ($i = 0; $i < $n; ++$i) {
        $p = ($i * 40503 + 17) & ($n - 1);
        if ($kind === 'native') {
            $keys[] = $i * 65537 + 17;
            $queries[] = $p * 65537 + 17;
        } else {
            $keys[] = 'user:' . $i;
            $queries[] = 'user:' . $p;
        }
    }

    $build = 0;
    $read = 0;
    $scan = 0;
    $full = 0;
    $hits = 0;
    $sum = 0;
    $count = 0;
    for ($r = 0; $r < $reps; ++$r) {
        $start = hrtime(true);
        if ($kind === 'native') {
            $result = nativeIndex($keys, $queries, $reserve);
        } elseif ($kind === 'object') {
            $result = objectIndex($keys, $queries, $reserve);
        } else {
            $result = mixedIndex($keys, $queries, $reserve);
        }
        $full += hrtime(true) - $start;
        $build += (int)$result[0];
        $read += (int)$result[1];
        $scan += (int)$result[2];
        $hits += (int)$result[3];
        $sum += (int)$result[4];
        $count += (int)$result[5];
    }
    echo 'build ', $build, ' ', $count, "\n";
    echo 'hit ', $read, ' ', $hits, "\n";
    echo 'scan ', $scan, ' ', $sum, "\n";
    echo 'full ', $full, ' ', $hits + $sum + $count, "\n";
}
