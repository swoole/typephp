<?php
declare(strict_types=1);

function protocolChr(int $value): string { return chr($value); }
function protocolChrMixed(mixed $value): string { return chr($value); }

function protocolEncode(int $length, int $seed): string
{
    $packet = '';
    for ($i = 0; $i < $length; ++$i) {
        $packet .= chr(($i + $seed) & 255);
    }
    return $packet;
}

function protocolAppend(string $byte, int $length): string
{
    $packet = '';
    for ($i = 0; $i < $length; ++$i) { $packet .= $byte; }
    return $packet;
}

function protocolXor(string $payload, int $key): string
{
    $packet = '';
    $length = strlen($payload);
    for ($i = 0; $i < $length; ++$i) {
        $packet .= chr(ord($payload[$i]) ^ $key);
    }
    return $packet;
}

function protocolRun(string $case, int $bytes, int $length): int
{
    $sum = 0;
    if ($case === 'chr_int') {
        for ($i = 0; $i < $bytes; ++$i) { $sum += ord(protocolChr($i & 255)); }
    } elseif ($case === 'chr_mixed') {
        $values = [0, 1, 31, 63, 64, 127, 128, 192, 254, 255];
        for ($i = 0; $i < $bytes; ++$i) { $sum += ord(protocolChrMixed($values[$i % 10])); }
    } else {
        $payload = str_repeat("\0\x7f\x80\xff", (int)($length / 4));
        $frames = (int)($bytes / $length);
        for ($frame = 0; $frame < $frames; ++$frame) {
            if ($case === 'encode') { $packet = protocolEncode($length, $frame); }
            elseif ($case === 'append') { $packet = protocolAppend('Q', $length); }
            elseif ($case === 'xor') { $packet = protocolXor($payload, $frame & 255); }
            else { throw new RuntimeException('Unknown protocol benchmark case'); }
            // Read and hash the full result, including embedded zero bytes.
            $sum += crc32($packet);
        }
    }
    return $sum;
}

function protocolCpu(): int
{
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}

function protocolObservations(): array
{
    $values = [];
    for ($i = 0; $i <= 255; ++$i) {
        $values[] = bin2hex(protocolChr($i));
        $values[] = bin2hex(protocolChrMixed($i));
    }
    foreach ([true, false, 65.0, '65', '-1', null, []] as $value) {
        try { $values[] = bin2hex(protocolChrMixed($value)); }
        catch (TypeError $error) { $values[] = 'TypeError'; }
    }
    foreach ([4, 32, 256, 4096] as $length) {
        $values[] = bin2hex(protocolEncode($length, 127));
        $values[] = bin2hex(protocolAppend("\0", $length));
        $values[] = bin2hex(protocolXor(str_repeat("\0\x7f\x80\xff", (int)($length / 4)), 165));
    }
    return $values;
}

function main(int $argc, array $argv): void
{
    $case = $argv[1];
    if ($case === 'semantics') { echo json_encode(protocolObservations()), "\n"; return; }
    if ($case === 'diagnostics') {
        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            echo 'diagnostic:', $severity, "\n";
            return true;
        });
        foreach ([-1, 256, PHP_INT_MIN, PHP_INT_MAX] as $value) {
            echo 'input:', $value, "\n";
            echo 'native:', bin2hex(protocolChr((int)$value)), "\n";
            echo 'mixed:', bin2hex(protocolChrMixed($value)), "\n";
        }
        restore_error_handler();
        return;
    }
    $bytes = (int)$argv[2];
    $length = (int)$argv[3];
    protocolRun($case, 65536, $length);
    $cpu = protocolCpu();
    $wall = hrtime(true);
    $checksum = protocolRun($case, $bytes, $length);
    $wall = hrtime(true) - $wall;
    $cpu = protocolCpu() - $cpu;
    echo json_encode(['case' => $case, 'bytes' => $bytes, 'length' => $length,
        'checksum' => $checksum, 'cpu_ns' => $cpu, 'ns' => $wall]), "\n";
}
