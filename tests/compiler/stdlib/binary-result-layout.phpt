--TEST--
Direct unpack result layouts preserve collisions, ownership, numeric keys and narrowed return errors
--FILE--
<?php
function layout(string $data): array|false { return unpack('Ca/Cq/a*payload', $data); }
function duplicateLayout(string $data): array|false { return unpack('Ckey/a*key', $data); }
function numericLayout(string $data): array|false { return unpack('a*1', $data); }
function leadingZeroLayout(string $data): array|false { return unpack('a*01', $data); }
function numericRepeatLayout(string $data): array|false { return unpack('C*1', $data); }
function narrowLayout(string $data): array|string { return unpack('Nfield', $data); }
function wrongLayout(string $data): string|false { return unpack('Cfield', $data); }
function main(): void
{
    $data = layout('ABbody');
    $copy = $data;
    $copy['a'] = 99;
    $copy[] = 'appended';
    echo json_encode($data), "\n", json_encode($copy), "\n";
    echo json_encode(duplicateLayout('ABC')), "\n";
    echo json_encode(numericLayout('ABC')), "\n";
    echo json_encode(leadingZeroLayout('ABC')), "\n";
    echo json_encode(numericRepeatLayout('ABC')), "\n";
    set_error_handler(function (int $severity, string $message, string $file, int $line): bool { return true; });
    var_dump(layout('A'));
    try { narrowLayout(''); echo "unexpected-false\n"; }
    catch (TypeError $error) { echo "false rejected\n"; }
    try { wrongLayout('A'); echo "unexpected-array\n"; }
    catch (TypeError $error) { echo "array rejected\n"; }
    restore_error_handler();
    set_error_handler(function (int $severity, string $message, string $file, int $line): bool { throw new RuntimeException('short input'); });
    try { layout('A'); echo "unexpected-return\n"; }
    catch (RuntimeException $error) { echo $error->getMessage(), "\n"; }
    restore_error_handler();
    echo json_encode(layout('ABbody')), "\n";
}
?>
--EXPECT--
{"a":65,"q":66,"payload":"body"}
{"a":99,"q":66,"payload":"body","0":"appended"}
{"key":"BC"}
{"1":"ABC"}
{"01":"ABC"}
{"11":65,"12":66,"13":67}
bool(false)
false rejected
array rejected
short input
{"a":65,"q":66,"payload":"body"}
