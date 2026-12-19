--TEST--
Map estimates preserve duplicate keys, conditional writes, repeated passes and mixed values
--FILE--
<?php
function indexEvents(array $ids): void {
    $last = std::map<string, int>();
    $seq = 0;
    foreach ($ids as $raw) {
        $key = (string)$raw;
        $last[$key] = ++$seq;
    }
    $counts = std::map<string, int>();
    for ($pass = 0; $pass < 3; ++$pass) {
        foreach ($ids as $raw) {
            $id = (string)$raw;
            if (isset($counts[$id])) {
                $counts[$id] += 1;
            } else {
                $counts[$id] = 1;
            }
        }
    }
    $sum = 0;
    foreach ($counts as $count) {
        $sum += $count;
    }
    echo count($last), ' ', $seq, ' ', count($counts), ' ', $sum, "\n";
    if ($seq > 0) {
        echo $last['id:0'], ' ', $counts['id:0'], "\n";
    }
}
function main(): void {
    indexEvents([]);
    $ids = [];
    for ($i = 0; $i < 32768; ++$i) {
        $ids[] = 'id:' . ($i % 16384);
    }
    indexEvents($ids);
    $mixed = std::map<string, any>();
    foreach ($ids as $p => $raw) {
        $value = (int)$p;
        if ($value % 2 === 0) {
            $mixed[(string)$raw] = (string)$value;
        } else {
            $mixed[(string)$raw] = $value;
        }
    }
    unset($mixed['id:0']);
    $copy = std::map<string, any>($mixed);
    $mixed->clear();
    $total = 0;
    foreach ($copy as $name => $item) {
        if ($copy[$name] !== $item) {
            echo "invalid entry\n";
        }
        $total += (int)$item;
    }
    var_dump($copy['id:1'], $copy['id:2'], count($copy), $total);
    $filtered = std::map<int, int>();
    for ($j = 0; $j < 32768; ++$j) {
        if ($j < 4) {
            $filtered[$j] = $j;
        }
    }
    var_dump(count($filtered), $filtered[3]);
}
?>
--EXPECT--
0 0 0 0
16384 32768 16384 98304
16385 6
int(16385)
string(5) "16386"
int(16383)
int(402628608)
int(4)
int(3)
