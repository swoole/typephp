--TEST--
Unary encoders preserve binary strings, read ordering, replacement arrays and type errors
--FILE--
<?php
declare(strict_types=1);

final class EncodingFields {
    public function __get(string $name): mixed {
        echo $name, "\n";
        return "a b/\0+";
    }
}

function encodeFields(mixed $row, mixed $object): void {
    echo rawurlencode($row['name']), "\n";
    echo base64_encode($object->name), "\n";
    echo basename($row['path']), "\n";
}

function encodeValue(mixed $v): void {
    echo '?q=' . urlencode($v), "\n";
    echo urlencode(str_replace(' ', '_', $v)), "\n";
    echo base64_encode($v), "\n";
}

function encodeInvalid(mixed $v): void {
    try { urlencode($v); } catch (TypeError $e) { echo "url\n"; }
    try { rawurlencode($v); } catch (TypeError $e) { echo "raw\n"; }
    try { base64_encode($v); } catch (TypeError $e) { echo "base64\n"; }
    try { basename($v); } catch (TypeError $e) { echo "path\n"; }
    try { urlencode(str_replace(' ', '_', $v)); } catch (TypeError $e) { echo "replace\n"; }
}

function encodeReference(mixed $name): void {
    encodeFields(['name' => &$name, 'path' => 'dir/file.txt'], new EncodingFields());
    encodeValue($name);
}

function main(): void {
    encodeReference("a b/\0+");
    encodeValue('');
    encodeInvalid(['a b']);
}
?>
--EXPECT--
a%20b%2F%00%2B
name
YSBiLwAr
file.txt
?q=a+b%2F%00%2B
a_b%2F%00%2B
YSBiLwAr
?q=


url
raw
base64
path
replace
