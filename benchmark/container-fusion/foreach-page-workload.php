<?php
// Compile the same file with the phase 13 and phase 14 compilers.
#[Native]
function sumPage(std::vector<uint16> $v, int $offset, int $size, bool $tail, bool $plain, int $limit): int {
    $sum = 0;
    if ($plain) {
        foreach ($v->filter(fn(uint16 $n): bool => $n % 2 === 0)
                   ->slice($offset, $size)
                   ->map(fn(uint16 $n): uint16 => $n * 3) as $i => $value) {
            $sum += $value + $i;
            if ($i + 1 === $limit) {
                break;
            }
        }
    } else {
        foreach ($v->filter(fn(uint16 $n): bool => $n % 2 === 0)
                   ->slice($tail ? -$size : $offset, $size)
                   ->map(fn(uint16 $n): uint16 => $n * 3) as $j => $item) {
            $sum += $item + $j;
            if ($j + 1 === $limit) {
                break;
            }
        }
    }
    return $sum;
}

function measurePage(std::vector<uint16> $v, string $name, bool $tail, bool $plain, int $limit): void {
    $size = 1024;
    $offset = 1024;
    $start = $tail ? 131072 - $size : $offset;
    $expected = 0;
    for ($k = 0; $k < $size; ++$k) {
        $expected += ((($start + $k) * 6) & 65535) + $k;
        if ($k + 1 === $limit) {
            break;
        }
    }
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($i = 0; $i < 40; ++$i) {
            $sum += sumPage($v, $offset, $size, $tail, $plain, $limit);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 40) {
            throw new RuntimeException('Dynamic foreach sum mismatch');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 40000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $name, $limit, $samples[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    for ($i = 0; $i < 262144; ++$i) {
        $v[] = $i & 65535;
    }
    measurePage($v, 'plain', false, true, 0);
    measurePage($v, 'page', false, false, 0);
    measurePage($v, 'tail', true, false, 0);
    measurePage($v, 'page', false, false, 16);
}
