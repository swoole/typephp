--TEST--
Field snapshots survive reentrant getters, ArrayAccess and throwing string conversions
--FILE--
<?php
declare(strict_types=1);

final class ReplacingFields implements ArrayAccess {
    public string $first = 'before';
    public function __get(string $key): mixed {
        echo "get ";
        $this->first = 'after';
        return 'end';
    }
    public function offsetExists(mixed $offset): bool { return true; }
    public function offsetGet(mixed $offset): mixed {
        echo $offset, ' ';
        if ($offset === 'first') { return $this->first; }
        $this->first = 'changed';
        return 'END';
    }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}

final class BrokenText {
    public function __toString(): string { throw new Exception("conversion"); }
}

function renderFields(mixed $row, string $text): void {
    $copy = $text;
    $text .= "{$row->first}:{$row->last}";
    echo $text, ' ', $copy, "\n";
    echo $row['first'] . ':' . $row['last'], "\n";
    echo strtolower($row['last']), ' ', (int)str_contains($row['first'], 'ang'), "\n";
}

function main(): void {
    renderFields(new ReplacingFields(), 'start-');
    $text = 'initial';
    foreach ([(object)['first'=>new BrokenText(), 'last'=>'ignored']] as $row) {
        try { $text .= $row->first . ':' . $row->last; }
        catch (Exception $e) { echo $e->getMessage(), ' ', $text, "\n"; }
    }
}
?>
--EXPECT--
get start-before:end start-
first last after:END
last end first 1
conversion initial
