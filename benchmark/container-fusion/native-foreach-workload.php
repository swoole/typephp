<?php
// Compile this file with both compilers. A zero limit visits every match.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

#[Native]
function sumRows(std::vector<Sample> $rows, bool $project, int $limit): int {
    $sum = 0;
    if ($project) {
        foreach ($rows->filter(fn(Sample $r): bool => $r->id < 32768)
                      ->map(fn(Sample $r): uint16 => $r->id * 3) as $i => $id) {
            $sum += $id;
            if ($i + 1 === $limit) {
                break;
            }
        }
    } else {
        foreach ($rows->filter(fn(Sample $r): bool => $r->id < 32768) as $j => $row) {
            $sum += $row->id;
            if ($j + 1 === $limit) {
                break;
            }
        }
    }
    return $sum;
}

function measureRows(std::vector<Sample> $rows, bool $project, int $limit): void {
    $expected = 0;
    $count = $limit === 0 ? 65536 : $limit;
    for ($k = 0; $k < $count; ++$k) {
        $id = $k & 32767;
        $expected += $project ? ($id * 3) & 65535 : $id;
    }
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($i = 0; $i < 10; ++$i) {
            $sum += sumRows($rows, $project, $limit);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 10) {
            throw new RuntimeException('Native foreach sum mismatch');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 10000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $project ? 'project' : 'object', $limit, $samples[4]);
}

function main(): void {
    $rows = std::vector<Sample>();
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $rows->push(new Sample($i & 65535));
    }
    measureRows($rows, false, 0);
    measureRows($rows, true, 0);
    measureRows($rows, false, 1024);
    measureRows($rows, true, 1024);
}
