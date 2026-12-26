<?php

#[Native]
function checkEvents(int $actual, int $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException("Unexpected Native cleanup sequence");
    }
}

function holdLifetime(NativeCounter $counter): void
{
    $entries = std::map<string, NativeLifetime>();
    $entries['held'] = new NativeLifetime(false);
    checkEvents($counter->collect(false), 0);
}

function main(): void
{
    $counter = new NativeCounter();
    $copy = clone $counter;
    var_dump($counter->add(3), $copy->value);
    $label = new NativeLabel();
    var_dump($label->name, $label->length(), $label->last());
    try {
        $failed = new NativeLifetime(true);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    // Only the first member and base were constructed.
    checkEvents($counter->collect(false), 13);
    holdLifetime($counter);
    // Finalize and resurrect, retain for a second GC, then release in reverse order.
    checkEvents($counter->collect(false), 4);
    checkEvents($counter->collect(false), 0);
    checkEvents($counter->collect(true), 213);
    echo "lifetime ok\n";
    try {
        NativeReader::checked(value: -1);
        throw new LogicException("Expected a C++ exception");
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== "invalid static argument") {
            throw $e;
        }
    }
    $reader = new NativeReader(NativeReader::checked());
    $readers = std::map<string, NativeReader>();
    $ordered = std::orderedMap<int, NativeReader>();
    $reader->save($ordered);
    $pair = std::array<NativeReader, [2]>();
    $pair[1] = $ordered[1];
    storeReader($readers, NativeReader::fromArray($pair));
    $vector = std::vector<NativeReader>();
    $vector[] = $readers['user'];
    if ($counter->readFirst($vector) !== $reader->read()) {
        throw new LogicException("Unexpected Native container element");
    }
    var_dump($readers['user']->read());
    try {
        $bad = new NativeReader(-1);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    } finally {
        echo "finally\n";
    }
    try {
        $empty = new NativeReader(0);
        $empty->read();
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
}
