<?php
declare(strict_types=1);

function unpackRows(string $case, int $n): int
{
    $pairs = [];
    $rows = [];
    $nested = [];
    for ($i = 0; $i < 64; ++$i) {
        $num = 1 + ($i * 5) % 7;
        $label = $i % 3 ? 'item_' . $i : 'red';
        $enabled = ($i % 4) !== 0;
        $pairs[] = [$i, $num, $label, $enabled];
        $rows[] = ['id' => $i, 'qty' => $num, 'name' => $label, 'active' => $enabled];
        $nested[] = ['id' => $i, 'data' => [$num, $label, $enabled]];
    }
    $sum = 0;
    if ($case === 'pairOne') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id]) {
                $sum += $id;
            }
        }
    } else if ($case === 'pairSum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id, $qty]) {
                $sum += $id + $qty;
            }
        }
    } else if ($case === 'pairProduct') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id, $qty]) {
                $sum += $id * $qty;
            }
        }
    } else if ($case === 'pairSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id, $qty]) {
                if ($qty > 3) { $sum += $id; }
            }
        }
    } else if ($case === 'pairLength') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id, , $name]) {
                $sum += $id + strlen($name);
            }
        }
    } else if ($case === 'pairMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id, , $name]) {
                if ($name === 'red') { $sum += $id; }
            }
        }
    } else if ($case === 'pairActive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id, , , $active]) {
                if ($active) { $sum += $id; }
            }
        }
    } else if ($case === 'pairWeight') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as [$id, $qty, $name, $active]) {
                if ($active) { $sum += $qty * $id + strlen($name); }
            }
        }
    } else if ($case === 'recordOne') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id]) {
                $sum += $id;
            }
        }
    } else if ($case === 'recordSum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id, 'qty' => $qty]) {
                $sum += $id + $qty;
            }
        }
    } else if ($case === 'recordProduct') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id, 'qty' => $qty]) {
                $sum += $id * $qty;
            }
        }
    } else if ($case === 'recordSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id, 'qty' => $qty]) {
                if ($qty > 3) { $sum += $id; }
            }
        }
    } else if ($case === 'recordLength') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id, 'name' => $name]) {
                $sum += $id + strlen($name);
            }
        }
    } else if ($case === 'recordMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id, 'name' => $name]) {
                if ($name === 'red') { $sum += $id; }
            }
        }
    } else if ($case === 'recordActive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id, 'active' => $active]) {
                if ($active) { $sum += $id; }
            }
        }
    } else if ($case === 'recordWeight') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as ['id' => $id, 'qty' => $qty, 'name' => $name, 'active' => $active]) {
                if ($active) { $sum += $qty * $id + strlen($name); }
            }
        }
    } else if ($case === 'nestedOne') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['data' => [$qty]]) {
                $sum += $qty;
            }
        }
    } else if ($case === 'nestedSum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['id' => $id, 'data' => [$qty]]) {
                $sum += $id + $qty;
            }
        }
    } else if ($case === 'nestedProduct') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['id' => $id, 'data' => [$qty]]) {
                $sum += $id * $qty;
            }
        }
    } else if ($case === 'nestedSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['id' => $id, 'data' => [$qty]]) {
                if ($qty > 3) { $sum += $id; }
            }
        }
    } else if ($case === 'nestedLength') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['id' => $id, 'data' => [, $name]]) {
                $sum += $id + strlen($name);
            }
        }
    } else if ($case === 'nestedMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['id' => $id, 'data' => [, $name]]) {
                if ($name === 'red') { $sum += $id; }
            }
        }
    } else if ($case === 'nestedActive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['id' => $id, 'data' => [, , $active]]) {
                if ($active) { $sum += $id; }
            }
        }
    } else if ($case === 'nestedWeight') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($nested as ['id' => $id, 'data' => [$qty, $name, $active]]) {
                if ($active) { $sum += $qty * $id + strlen($name); }
            }
        }
    } else if ($case === 'indexOne') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id]) {
                $sum += $index + $id;
            }
        }
    } else if ($case === 'indexSum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id, $qty]) {
                $sum += $index + $id + $qty;
            }
        }
    } else if ($case === 'indexProduct') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id, $qty]) {
                $sum += $index + $id * $qty;
            }
        }
    } else if ($case === 'indexSkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id, $qty]) {
                if ($qty > 3) { $sum += $index + $id; }
            }
        }
    } else if ($case === 'indexLength') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id, , $name]) {
                $sum += $index + $id + strlen($name);
            }
        }
    } else if ($case === 'indexMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id, , $name]) {
                if ($name === 'red') { $sum += $index + $id; }
            }
        }
    } else if ($case === 'indexActive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id, , , $active]) {
                if ($active) { $sum += $index + $id; }
            }
        }
    } else if ($case === 'indexWeight') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($pairs as $index => [$id, $qty, $name, $active]) {
                if ($active) { $sum += $index + $qty * $id + strlen($name); }
            }
        }
    } else if ($case === 'keyOne') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id]) {
                $sum += $index + $id;
            }
        }
    } else if ($case === 'keySum') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id, 'qty' => $qty]) {
                $sum += $index + $id + $qty;
            }
        }
    } else if ($case === 'keyProduct') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id, 'qty' => $qty]) {
                $sum += $index + $id * $qty;
            }
        }
    } else if ($case === 'keySkip') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id, 'qty' => $qty]) {
                if ($qty > 3) { $sum += $index + $id; }
            }
        }
    } else if ($case === 'keyLength') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id, 'name' => $name]) {
                $sum += $index + $id + strlen($name);
            }
        }
    } else if ($case === 'keyMatch') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id, 'name' => $name]) {
                if ($name === 'red') { $sum += $index + $id; }
            }
        }
    } else if ($case === 'keyActive') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id, 'active' => $active]) {
                if ($active) { $sum += $index + $id; }
            }
        }
    } else if ($case === 'keyWeight') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $index => ['id' => $id, 'qty' => $qty, 'name' => $name, 'active' => $active]) {
                if ($active) { $sum += $index + $qty * $id + strlen($name); }
            }
        }
    } else {
        return -1;
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'pairOne', 'pairSum', 'pairProduct', 'pairSkip', 'pairLength', 'pairMatch', 'pairActive', 'pairWeight',
        'recordOne', 'recordSum', 'recordProduct', 'recordSkip', 'recordLength', 'recordMatch', 'recordActive', 'recordWeight',
        'nestedOne', 'nestedSum', 'nestedProduct', 'nestedSkip', 'nestedLength', 'nestedMatch', 'nestedActive', 'nestedWeight',
        'indexOne', 'indexSum', 'indexProduct', 'indexSkip', 'indexLength', 'indexMatch', 'indexActive', 'indexWeight',
        'keyOne', 'keySum', 'keyProduct', 'keySkip', 'keyLength', 'keyMatch', 'keyActive', 'keyWeight',
    ];
    foreach ($cases as $case) {
        unpackRows($case, 500);
        $start = hrtime(true);
        $checksum = unpackRows($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
