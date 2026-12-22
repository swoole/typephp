<?php

#[Native]
class NativeStackPromotionFixture
{
    public int $value = 0;

    public function __construct(int $value)
    {
        $this->value = $value;
    }

    public function read(): int
    {
        return $this->value;
    }
}

function promotedNativeObject(): int
{
    $value = new NativeStackPromotionFixture(42);
    return $value->read();
}

function escapedNativeObject(): NativeStackPromotionFixture
{
    $value = new NativeStackPromotionFixture(42);
    return $value;
}

#[Native]
class NativeStackFinalizerFixture
{
    public int $value = 42;

    public function __destruct()
    {
    }
}

function finalizedNativeObject(): int
{
    $value = new NativeStackFinalizerFixture();
    return $value->value;
}

#[Native]
class NativeStackPromotionBase
{
    public int $value = 42;

    private function readPrivate(): int
    {
        return $this->value;
    }

    public function readFromBase(): int
    {
        return $this->readPrivate();
    }
}

#[Native]
class NativeStackPromotionChild extends NativeStackPromotionBase
{
    public function readFromBase(): int
    {
        return parent::readFromBase() + 1;
    }
}

function inheritedNativeObject(): int
{
    $value = new NativeStackPromotionChild();
    return $value->readFromBase();
}

#[Native]
final class NativeCompactScalarFixture
{
    public int32 $number = 0;
    public int8 $tag = 0;
    public uint16 $flags = 0;
    public float32 $ratio = 0.0;
}

function loopLocalReceiver(int $count): int
{
    $sum = 0;
    while ($count > 0) {
        $entry = new NativeStackPromotionFixture($count);
        $sum += $entry->read() + $entry->value;
        $count--;
    }
    return $sum;
}

function loopHeapReceiver(int $count): int
{
    $sum = 0;
    for ($i = 0; $i < $count; $i++) {
        $entry = new NativeStackFinalizerFixture();
        $sum += $entry->value;
    }
    return $sum;
}

function loopCarriedReceiver(): int
{
    for ($i = 0; $i < 3; $i++) {
        $entry = new NativeStackPromotionFixture($i);
        $entry->value++;
    }
    return $entry->read();
}

#[Native]
class NativeLoopOwner
{
    public NativeStackPromotionFixture $child;
    public int $count = 0;
}

function mixedLoopStorage(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $owner = new NativeLoopOwner();
        $sample = new NativeCompactScalarFixture();
        $sample->number = (int) $row;
        $owner->count = $sample->number;
        $sum += $owner->count;
    }
    return $sum;
}

function readField(int $field): int
{
    return $field;
}

function borrowPoint(NativeStackPromotionFixture $point): int
{
    return $point->value + 2;
}

function keepPoint(NativeStackPromotionFixture $point): NativeStackPromotionFixture
{
    return $point;
}

function updateField(int &$value): void
{
    $value++;
}

function consumeTemporaryPoints(int $n): int
{
    $sum = 0;
    while ($n > 0) {
        $sum += (new NativeStackPromotionFixture($n))->read();
        $sum += (new NativeStackPromotionFixture($n))->value;
        $original = new NativeStackPromotionFixture($n);
        $alias = $original;
        $sum += $alias->read();
        $sum += readField($original->value);
        $readOnly = new NativeStackPromotionFixture($n);
        $sum += borrowPoint($readOnly);
        $n--;
    }
    return $sum;
}

function returnNativeScalar(): int
{
    $item = new NativeStackPromotionFixture(42);
    return $item->value;
}

function retainedArguments(int $n): int
{
    $sum = 0;
    while ($n > 0) {
        $kept = new NativeStackPromotionFixture($n);
        $saved = keepPoint($kept);
        $updated = new NativeStackPromotionFixture($n);
        updateField($updated->value);
        $sum += $updated->value + $saved->value;
        $n--;
    }
    return $sum;
}

#[Native]
class NativePromotedScalars
{
    public float $weight = 1.5;
    public bool $enabled = false;

    public function __construct(public int $id, bool $enabled)
    {
        $this->enabled = $enabled;
        $this->weight = $id;
    }
}

#[Native]
class NativeCheckedScalar
{
    public int $id;

    public function __construct(int $id)
    {
        if ($id < 0) {
            throw new RuntimeException('negative');
        }
        $this->id = $id;
    }
}

#[Native]
class NativeComputedScalar
{
    public int $id;

    public function __construct(int $id)
    {
        $this->id = abs($id);
    }
}
