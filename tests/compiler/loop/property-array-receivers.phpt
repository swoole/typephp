--TEST--
Indexed object calls retain dispatch, nullsafe defaults and array copy-on-write
--FILE--
<?php
class Entry {
    public int $id = 2;
    public array $data = ['v' => 3];
    public function read(string $key): int {
        return $this->data[$key] ?? 9;
    }
    public function add(int $delta): int {
        return $this->id + $delta;
    }
}
class AlternateEntry extends Entry {
    public function read(string $key): int {
        return 17;
    }
    public function add(int $delta): int {
        return $delta + 20;
    }
}
class MagicEntry {
    public function __call(string $name, array $args): int {
        return 100 + $args[0];
    }
}
class CountingEntry extends Entry {
    public int $calls = 0;
    public function add(int $delta): int {
        $this->calls++;
        if ($delta === 2) {
            throw new RuntimeException('stop');
        }
        return $delta;
    }
}
class EntryList {
    public array $entries = [];
}

function main(): void {
    $list = new EntryList();
    $a = new Entry();
    $b = new AlternateEntry();
    $list->entries = [$a, $b, null];
    $copy = $a->data;
    $sum = 0;
    for ($i = 0; $i < 6; $i++) {
        $sum += $list->entries[$i % 3]?->add($i & 3) ?? 7;
        $sum += $list->entries[$i % 3]?->id ?? 5;
        $list->entries[$i & 1]->id = $i + 4;
        $list->entries[$i & 1]->data['v'] = $i & 3;
        $k = ($i & 2) ? 'v' : 'other';
        $sum += $list->entries[$i & 1]->read($k);
        $sum += $list->entries[$i & 1]->data[$k] ?? 8;
    }
    echo json_encode([$copy, $a, $b, $sum]), "\n";
    $counter = new CountingEntry();
    $list->entries = [new MagicEntry(), $counter, $counter, null];
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        try {
            $sum += $list->entries[$i]?->add($i) ?? 8;
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
    echo $sum, " ", $counter->calls, "\n";
}
?>
--EXPECT--
[{"v":3},{"id":8,"data":{"v":0}},{"id":9,"data":{"v":1}},201]
stop
109 2
