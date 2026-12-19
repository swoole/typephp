<?php

class IndexRow
{
    public function __construct(public int $value) {}
}

// Compare object allocation independently of table growth.
function createRows(array $ids): int
{
    $sum = 0;
    foreach ($ids as $i => $id) {
        $row = new IndexRow((int)$i + 1);
        $sum += $row->value;
    }
    return $sum;
}

function indexExisting(array $ids, array $rows): int
{
    $map = std::map<string, IndexRow>();
    $map->reserve(count($ids));
    foreach ($ids as $i => $id) {
        $map[(string)$id] = $rows[$i];
    }
    return count($map) + $map[(string)$ids[0]]->value;
}

function indexNew(array $ids): int
{
    $map = std::map<string, IndexRow>();
    $map->reserve(count($ids));
    foreach ($ids as $i => $id) {
        $map[(string)$id] = new IndexRow((int)$i + 1);
    }
    return count($map) + $map[(string)$ids[0]]->value;
}

function indexAuto(array $ids): int
{
    $map = std::map<string, IndexRow>();
    foreach ($ids as $i => $id) {
        $map[(string)$id] = new IndexRow((int)$i + 1);
    }
    return count($map) + $map[(string)$ids[0]]->value;
}

function indexLocal(array $ids): int
{
    $map = std::map<string, int>();
    foreach ($ids as $i => $id) {
        $key = (string)$id;
        $value = (int)$i + 1;
        $map[$key] = $value;
    }
    return count($map) + $map[(string)$ids[0]];
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $reps = (int)$argv[2];
    $ids = [];
    $rows = [];
    for ($i = 0; $i < $n; ++$i) {
        $ids[] = 'user:' . $i;
        $rows[] = new IndexRow($i + 1);
    }
    $sum = 0;
    $start = hrtime(true);
    for ($r = 0; $r < $reps; ++$r) {
        $sum += createRows($ids);
    }
    echo 'create ', hrtime(true) - $start, ' ', $sum, "\n";
    $sum = 0;
    $start = hrtime(true);
    for ($r = 0; $r < $reps; ++$r) {
        $sum += indexExisting($ids, $rows);
    }
    echo 'existing ', hrtime(true) - $start, ' ', $sum, "\n";
    $sum = 0;
    $start = hrtime(true);
    for ($r = 0; $r < $reps; ++$r) {
        $sum += indexNew($ids);
    }
    echo 'new ', hrtime(true) - $start, ' ', $sum, "\n";
    $sum = 0;
    $start = hrtime(true);
    for ($r = 0; $r < $reps; ++$r) {
        $sum += indexAuto($ids);
    }
    echo 'auto ', hrtime(true) - $start, ' ', $sum, "\n";
    $sum = 0;
    $start = hrtime(true);
    for ($r = 0; $r < $reps; ++$r) {
        $sum += indexLocal($ids);
    }
    echo 'local ', hrtime(true) - $start, ' ', $sum, "\n";
}
