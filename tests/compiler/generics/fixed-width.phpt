--TEST--
Fixed-width Std storage converts keys and values and preserves PHP expression types
--FILE--
<?php
#[Native]
class Sample {
    public uint8 $key;
    public int16 $value;
    public float32 $ratio;
    public uint64 $bits;
    public std::map<uint8, float32> $temperatures;
}
function adjust(std::map<uint8, int16> $table): std::map<uint8, int16> {
    $table[257] += 2;
    return $table;
}
function importKeys(array $source): int {
    $map = std::map<uint8, uint16>($source);
    return count($map) + $map[1];
}
function writeDynamic(std::map<uint8, float32> $m, $key, $value): void {
    $m[$key] = $value;
}
#[Native]
function byId(Sample $s): std::map<uint8, Sample> {
    $items = std::map<uint8, Sample>();
    $items[$s->key] = $s;
    return $items;
}
function main(): void {
    $s = new Sample();
    $s->key = 1;
    $s->value = -12;
    $s->ratio = 1.25;
    $s->bits = -1;
    $table = std::map<uint8, int16>();
    $table[$s->key] = $s->value;
    $result = adjust($table);
    var_dump($result[1], isset($result[257]), empty($result[1]));
    foreach ($result as $key => $value) {
        var_dump($key, $value);
    }
    unset($result[257]);
    var_dump(count($result));

    $bytes = std::vector<uint8>([255, 256, $s->key]);
    $bytes[] = $s->key;
    $bytes[1] = 258;
    $bytes[1] += 255;
    var_dump($bytes[0]++, $bytes[0], $bytes[1], $bytes[2], $bytes[3]);

    $floats = std::array<float32, [2, 2]>([[1.25, 2], [0, 0]]);
    $floats[1] = $floats[0];
    $floats[0][0] = $s->ratio;
    $floats[0][1] = 16777217;
    $floats[1][0] += 0.25;
    var_dump($floats[0][0], $floats[0][1], $floats[1][0]);
    $ordered = std::orderedMap<int8, uint32>([-2 => -1, 2 => 42]);
    foreach ($ordered as $k => $v) {
        var_dump($k, $v);
    }
    $wide = std::map<uint64, uint64>();
    $wide[$s->bits] = $s->bits;
    var_dump($wide[-1], $wide[-1] < 0);
    $narrow = std::map<int32, uint16>([$s->key => $s->value]);
    var_dump($narrow[1]);
    var_dump(importKeys([1 => 7, 257 => 65539]));

    $phpWide = (array) $wide;
    $phpGrid = (array) $floats;
    $phpBytes = (array) $bytes;
    var_dump(array_key_first($phpWide), $phpWide[-1], $phpGrid[0][0], $phpBytes[1]);
    $floats->clear();
    var_dump($floats[1][0]);

    $s->temperatures[$s->key] = $s->ratio;
    var_dump($s->temperatures[257]);
    $objects = byId($s);
    $s->value = 33;
    var_dump($objects[257]->value);
    $dynamic = std::map<uint8, float32>();
    writeDynamic($dynamic, 257, 12);
    var_dump($dynamic[1]);
    try {
        writeDynamic($dynamic, '1', 2);
    } catch (TypeError $e) {
        echo "bad key\n";
    }
    try {
        writeDynamic($dynamic, 1, '2');
    } catch (TypeError $e) {
        echo "bad value\n";
    }
}
?>
--EXPECT--
int(-10)
bool(true)
bool(false)
int(1)
int(-10)
int(0)
int(255)
int(0)
int(1)
int(1)
int(1)
float(1.25)
float(16777216)
float(1.5)
int(-2)
int(4294967295)
int(2)
int(42)
int(-1)
bool(true)
int(65524)
int(4)
int(-1)
int(-1)
float(1.25)
int(1)
float(0)
float(1.25)
int(33)
float(12)
bad key
bad value
