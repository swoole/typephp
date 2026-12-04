--TEST--
Binary reader snapshots survive later arguments and reentrant warnings with private result writes
--FILE--
<?php
function readReentrant(string &$data): array|false { return unpack('@99/Cvalue/a*tail', $data); }
function replaceBytes(string &$data): int { $data = 'Z'; return 1; }
function readOrderedOffset(string &$data): array|false { return unpack('Cvalue/a*tail', $data, replaceBytes($data)); }
function sourceBytes(int &$calls): string { ++$calls; return 'ABC'; }
function readReturned(int &$calls): array|false { return unpack('Cvalue/a*tail', sourceBytes($calls)); }
function readDuplicate(string $data): array|false { return unpack('Ckey/a*key', $data); }
function readNumericKeys(string $data): array|false { return unpack('C1/a*01', $data); }
function main(): void
{
    $data = 'ABC';
    set_error_handler(function (int $severity, string $message, string $file, int $line) use (&$data): bool {
        $data = 'Q';
        echo 'warning:', $severity, "\n";
        return true;
    });
    $decoded = readReentrant($data);
    restore_error_handler();
    echo json_encode($decoded), ':', $data, "\n";
    $data = 'ABC';
    $decoded = readOrderedOffset($data);
    echo json_encode($decoded), ':', $data, "\n";
    $calls = 0;
    echo json_encode(readReturned($calls)), ':', $calls, "\n";
    echo json_encode(readDuplicate('ABC')), "\n";
    echo json_encode(readNumericKeys('ABC')), "\n";
}
?>
--EXPECT--
warning:2
{"value":65,"tail":"BC"}:Q
{"value":66,"tail":"C"}:Z
{"value":65,"tail":"BC"}:1
{"key":"BC"}
{"1":65,"01":"BC"}
