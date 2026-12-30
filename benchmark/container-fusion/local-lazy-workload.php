<?php
// Each column measures 200,000 calls with a different share rate, in ms.
function updateValue(std::vector<int> $items): void {
    $items[0] += 1;
}

function localValue(int $i, bool $share): int {
    $items = std::vector<int>();
    $items[] = $i;
    if ($share) {
        updateValue($items);
    }
    return $items[0];
}

function timed(int $percent): float {
    $sum = std::int(0);
    $start = hrtime(true);
    for ($i = std::int(0); $i < 200000; ++$i) {
        $sum += localValue($i, ($i % 100) < $percent);
    }
    $end = hrtime(true);
    if ($sum !== 19999900000 + 2000 * $percent) {
        throw new RuntimeException('Invalid sharing checksum');
    }
    return ($end - $start) / 1e6;
}

function main(): void {
    echo "0% 1% 10% 100%\n";
    for ($pass = 0; $pass < 7; ++$pass) {
        echo timed(0), ' ', timed(1), ' ', timed(10), ' ', timed(100), "\n";
    }
}
