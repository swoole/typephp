<?php
// Save the transformed Vector in the baseline so both paths use the same
// filter/map fusion. Only the final lookup differs.
#[Native]
function readValue(std::vector<uint16> $v, int $pos, bool $fused): int {
    if ($fused) {
        return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)
                 ->map(fn(uint16 $n): uint16 => $n * 3)->getOrDefault($pos, 1);
    }
    $mapped = $v->filter(fn(uint16 $n): bool => $n % 2 === 0)
                ->map(fn(uint16 $n): uint16 => $n * 3);
    return $mapped->getOrDefault($pos, 1);
}

#[Native]
function hasPosition(std::vector<uint16> $v, int $pos, bool $fused): bool {
    if ($fused) {
        return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)->keyExists($pos);
    }
    $even = $v->filter(fn(uint16 $n): bool => $n % 2 === 0);
    return $even->keyExists($pos);
}

function measure(std::vector<uint16> $v, int $pos, bool $read, bool $fused): float {
    $check = 0;
    $start = hrtime(true);
    for ($i = 0; $i < 5; ++$i) {
        $check += $read ? readValue($v, $pos, $fused) : (hasPosition($v, $pos, $fused) ? 1 : 0);
    }
    $elapsed = hrtime(true) - $start;
    $expected = $read ? ($pos === 8192 ? 49152 : 1) : ($pos === 8192 ? 1 : 0);
    if ($check !== $expected * 5) {
        throw new RuntimeException('Lookup result mismatch');
    }
    return $elapsed / 5000000.0;
}

function compare(std::vector<uint16> $v, int $pos, bool $read): void {
    $staged = [];
    $fused = [];
    for ($i = 0; $i < 10; ++$i) {
        if (($i & 1) === 0) {
            $s = measure($v, $pos, $read, false);
            $f = measure($v, $pos, $read, true);
        } else {
            $f = measure($v, $pos, $read, true);
            $s = measure($v, $pos, $read, false);
        }
        if ($i > 0) {
            $staged[] = $s;
            $fused[] = $f;
        }
    }
    sort($fused);
    sort($staged);
    printf("%s %d staged %.4f ms  fused %.4f ms  %.2fx\n",
        $read ? 'getOrDefault' : 'keyExists', $pos, $staged[4], $fused[4], $staged[4] / $fused[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    $v->reserve(1048576);
    for ($i = 0; $i < 1048576; ++$i) {
        $v->push($i & 65535);
    }
    compare($v, 8192, true);
    compare($v, 8192, false);
    compare($v, 524288, true);
    compare($v, 524288, false);
}
