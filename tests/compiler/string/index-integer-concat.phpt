--TEST--
Integer concatenation preserves binary literal edges and converts array elements only once
--FILE--
<?php
class PrefixSource {
    public function __toString(): string {
        echo "converted\n";
        return 'prefix';
    }
}
function makeLabels(array $row, int $id): void {
    $labels = [$row[0] . $id];
    echo $labels[0], ' ', bin2hex("a\0" . $id . "\0b"), "\n";
    echo implode(',', preg_filter('/\d/', 'X', [$row[1] . $id])), "\n";
}
function main(): void {
    makeLabels([new PrefixSource(), 't7'], -12);
    makeLabels([8, 'row'], 0);
}
?>
--EXPECT--
converted
prefix-12 61002d31320062
tX-XX
80 6100300062
rowX
