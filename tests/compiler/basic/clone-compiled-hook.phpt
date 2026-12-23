--TEST--
Compiled clone hooks preserve shallow copies, exceptions and runtime dispatch
--FILE--
<?php
class ClonePayload
{
    public int $version = 0;
}

#[AllowDynamicProperties]
class CloneRecord
{
    public array $tags = ['one'];
    public string $name = 'original';
    public ClonePayload $payload;
    public bool $fail = false;

    public function __clone(): void
    {
        $this->tags[] = 'two';
        $this->name = 'copy';
        $this->payload->version++;
        if ($this->fail) {
            throw new RuntimeException('clone failed');
        }
    }
}

class ChildRecord extends CloneRecord
{
    public function __clone(): void
    {
        $this->name = 'child';
    }
}

function copyRecord(CloneRecord $source): CloneRecord
{
    return clone $source;
}

function main(): void
{
    $record = new CloneRecord();
    $record->payload = new ClonePayload();
    $record->fail = true;
    try {
        $failed = clone $record;
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    $record->fail = false;
    $copy = clone $record;
    echo $record->name, ' ', implode(',', $record->tags), "\n";
    echo $copy->name, ' ', implode(',', $copy->tags), "\n";
    var_dump($record->payload === $copy->payload, $record->payload->version);
    echo copyRecord(new ChildRecord())->name, "\n";
    $shared = std::any('shared');
    $record->name = &$shared;
    $linked = clone $record;
    var_dump($shared, $record->name);
    $record->extra = 'dynamic';
    $dynamic = clone $record;
    var_dump($dynamic->extra);
}
?>
--EXPECT--
clone failed
original one
copy one,two
bool(true)
int(2)
child
string(4) "copy"
string(4) "copy"
string(7) "dynamic"
