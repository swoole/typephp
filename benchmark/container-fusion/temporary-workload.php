<?php
// Compile the same workload with phase 20 and phase 21.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

function query(std::vector<uint16> $ids, std::vector<Sample> $rows, int $mode): int {
    if ($mode === 0) {
        return cappedSum($ids, 32767);
    }
    if ($mode === 1) {
        return narrowedCount($ids);
    }
    if ($mode === 2) {
        return pageCount($ids, 1024);
    }
    if ($mode === 3) {
        return nativeSum($rows, 32767);
    }
    return firstMatch($rows);
}

function cappedSum(std::vector<uint16> $ids, int $limit): int {
    $odd = $ids->filter(fn(uint16 $n): bool => $n % 2 === 1);
    $capped = $odd->map(fn(uint16 $n): int => $n > $limit ? $limit : $n);
    return $capped->reduce(fn(int $s, int $x): int => $s + $x, 0);
}

function narrowedCount(std::vector<uint16> $ids): int {
    $bytes = $ids->map(fn(uint16 $n): uint8 => $n * 3);
    $small = $bytes->filter(fn(uint8 $n): bool => $n < 64);
    return count($small);
}

function pageCount(std::vector<uint16> $ids, int $offset): int {
    $selected = $ids->filter(fn(uint16 $n): bool => $n % 2 === 1);
    $page = $selected->slice($offset, 1024);
    return $page->count();
}

function nativeSum(std::vector<Sample> $rows, int $limit): int {
    $odd = $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1);
    $capped = $odd->map(fn(Sample $r): int => $r->id > $limit ? $limit : $r->id);
    return $capped->reduce(fn(int $s, int $x): int => $s + $x, 0);
}

function firstMatch(std::vector<Sample> $rows): int {
    $matches = $rows->filter(fn(Sample $r): bool => $r->id >= 1024);
    $first = $matches->first();
    return $first->id;
}

function measure(std::vector<uint16> $ids, std::vector<Sample> $rows,
                 int $mode, string $label, int $expected): void {
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($i = 0; $i < 5; ++$i) {
            $sum += query($ids, $rows, $mode);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 5) {
            throw new RuntimeException('Wrong temporary pipeline result');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 5000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $label, $expected, $samples[4]);
}

function main(): void {
    $ids = std::vector<uint16>();
    $rows = std::vector<Sample>();
    $ids->reserve(131072);
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $ids->push($i & 65535);
        $rows->push(new Sample($i & 65535));
    }
    // Sum of the first 16,384 odd IDs, then 16,384 copies of the cap, twice.
    $sum = 2 * (16384 * 16384 + 16384 * 32767);
    measure($ids, $rows, 0, 'clamp', $sum);
    // Multiplying by three permutes the low byte, so one quarter of the IDs pass.
    measure($ids, $rows, 1, 'narrow', 32768);
    measure($ids, $rows, 2, 'page', 1024);
    measure($ids, $rows, 3, 'native-clamp', $sum);
    measure($ids, $rows, 4, 'native-first', 1024);
}
