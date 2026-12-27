<?php
// Compile the same file with the phase 17 and phase 18 compilers.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

#[Native]
function page(std::vector<Sample> $rows, int $offset, int $length): std::vector<Sample> {
    return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->slice($offset, $length);
}

#[Native]
function pageCheck(std::vector<Sample> $rows, int $offset, int $length): int {
    $result = page($rows, $offset, $length);
    return $result->count() + $result->first()->id + $result->last()->id;
}

#[Native]
function query(std::vector<Sample> $rows, int $mode, int $offset, int $length): int {
    if ($mode === 0) {
        return pageCheck($rows, $offset, $length);
    }
    if ($mode === 1) {
        return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)
                    ->slice($offset, $length)->count();
    }
    return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)
                ->slice($offset, $length)
                ->map(fn(Sample $r): uint16 => $r->id * 3)
                ->reduce(fn(int $sum, uint16 $n): int => $sum + $n, 0);
}

function measure(std::vector<Sample> $rows, int $mode, string $name, int $offset, int $length): void {
    // Exactly half the rows match. Derive the expected IDs without container operations.
    $start = $offset < 0 ? 65536 + $offset : $offset;
    $end = $length < 0 ? 65536 + $length : $start + $length;
    $expected = $end - $start;
    if ($mode === 0) {
        $expected += ((2 * $start + 1) & 65535) + ((2 * $end - 1) & 65535);
    } elseif ($mode === 2) {
        $expected = 0;
        for ($k = $start; $k < $end; ++$k) {
            $expected += ((2 * $k + 1) * 3) & 65535;
        }
    }
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($i = 0; $i < 5; ++$i) {
            $sum += query($rows, $mode, $offset, $length);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 5) {
            throw new RuntimeException('Native slice result mismatch');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 5000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $name, $offset, $samples[4]);
}

function main(): void {
    $rows = std::vector<Sample>();
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $rows->push(new Sample($i & 65535));
    }
    measure($rows, 0, 'page', 1024, 1024);
    measure($rows, 0, 'page', -1024, 1024);
    measure($rows, 1, 'count', 1024, 1024);
    measure($rows, 2, 'sum', 1024, 1024);
    measure($rows, 2, 'sum', -1024, 1024);
    measure($rows, 2, 'drop-tail', 0, -1024);
}
