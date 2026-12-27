<?php
// Store intermediate vectors explicitly on the staged path.
#[Native]
function sumMiddle(std::vector<uint16> $v, bool $fused): int {
    if ($fused) {
        return $v->slice(262144, 524288)->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
    }
    $middle = $v->slice(262144, 524288);
    return $middle->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
}

#[Native]
function sumDynamicPage(std::vector<uint16> $v, int $offset, int $length, bool $fused): int {
    if ($fused) {
        return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)->slice($offset, $length)
                 ->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
    }
    $even = $v->filter(fn(uint16 $n): bool => $n % 2 === 0);
    $page = $even->slice($offset, $length);
    return $page->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
}

#[Native]
function sumSlice(std::vector<uint16> $v, int $mode, bool $fused): int {
    if ($mode >= 3) {
        $offset = $mode === 3 ? 8192 : ($mode === 4 ? 516096 : -8192);
        return sumDynamicPage($v, $offset, 8192, $fused);
    }
    if ($mode === 0) {
        return sumMiddle($v, $fused);
    }
    if ($fused) {
        if ($mode === 1) {
            return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)->slice(8192, 8192)
                     ->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
        }
        return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)->slice(516096, 8192)
                 ->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
    }
    $even = $v->filter(fn(uint16 $n): bool => $n % 2 === 0);
    $page = $even->slice($mode === 1 ? 8192 : 516096, 8192);
    return $page->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
}

function measureSlice(std::vector<uint16> $v, int $mode, bool $fused): float {
    $check = 0;
    $start = hrtime(true);
    for ($i = 0; $i < 10; ++$i) {
        $check += sumSlice($v, $mode, $fused);
    }
    $elapsed = hrtime(true) - $start;
    $expected = $mode === 0 ? 17179607040 : (($mode === 1 || $mode === 3) ? 201318400 : 469753856);
    if ($check !== $expected * 10) {
        throw new RuntimeException('Slice sum mismatch');
    }
    return $elapsed / 10000000.0;
}

function compareSlice(std::vector<uint16> $v, int $mode, string $label): void {
    $staged = [];
    $fused = [];
    for ($i = 0; $i < 10; ++$i) {
        if (($i & 1) === 0) {
            $s = measureSlice($v, $mode, false);
            $f = measureSlice($v, $mode, true);
        } else {
            $f = measureSlice($v, $mode, true);
            $s = measureSlice($v, $mode, false);
        }
        if ($i > 0) {
            $staged[] = $s;
            $fused[] = $f;
        }
    }
    sort($fused);
    sort($staged);
    $path = $mode === 5 ? 'fallback' : 'fused';
    printf("%s staged %.4f ms  %s %.4f ms  %.2fx\n",
        $label, $staged[4], $path, $fused[4], $staged[4] / $fused[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    $v->reserve(1048576);
    for ($i = 0; $i < 1048576; ++$i) {
        $v->push($i & 65535);
    }
    compareSlice($v, 0, 'Middle');
    compareSlice($v, 1, 'Early page');
    compareSlice($v, 2, 'Last page');
    compareSlice($v, 3, 'Dynamic early');
    compareSlice($v, 4, 'Dynamic last');
    compareSlice($v, 5, 'Dynamic negative');
}
