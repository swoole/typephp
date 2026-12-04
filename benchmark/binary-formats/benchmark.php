<?php
declare(strict_types=1);

function wireHeader(int $a, int $b): string { return pack('NN', $a, $b); }
function wirePacket(int $a, int $b, string $body): string { return pack('NN', $a, $b) . $body; }
function wireSegments(int $a, int $b, string $body): string
{
    return pack('N', $a) . pack('n', $b) . $body . pack('V', $a) . $body;
}
function wireRead(string $data): array|false { return unpack('Nfirst/Nsecond', $data); }
function wireReadMany(string $data): array|false { return unpack('N*', $data); }
function wireReadNamed(string $data): array|false { return unpack('N*value', $data); }
function wireReadFixed(string $data): array|false { return unpack('N16', $data); }
function wireReadLittle(string $data): array|false { return unpack('Vfirst/vsecond', $data); }
function wireReadFloats(string $data): array|false { return unpack('ga/Gb/ec/Ed', $data); }
function wireReadText(string $data): array|false { return unpack('Nsize/nkind/a*body', $data); }
function wireReadDynamic(string $format, string $data): array|false { return unpack($format, $data); }
function wireDynamic(string $format, int $a, int $b): string { return pack($format, $a, $b); }

function runWire(string $case, int $iterations, int $length): int
{
    $body = str_repeat('Q', $length);
    $data = hex2bin('0000002a00001000');
    $many = str_repeat($data, 8);
    $little = hex2bin('2a0000000010');
    $floats = hex2bin('0000a03f402000000000000000000e404012000000000000');
    $text = hex2bin('000000200007') . str_repeat('B', 32);
    $sum = 0;
    for ($i = 0; $i < $iterations; ++$i) {
        if ($case === 'header') { $sum += crc32(wireHeader($i, $i + 1)); }
        elseif ($case === 'packet') { $sum += crc32(wirePacket($i, $i + 1, $body)); }
        elseif ($case === 'segments') { $sum += crc32(wireSegments($i, $i & 65535, $body)); }
        elseif ($case === 'unpack') {
            $values = wireRead($data);
            $sum += $values['first'] + $values['second'];
        } elseif ($case === 'unpack_star') {
            $values = wireReadMany($many);
            $sum += $values[1] + $values[16];
        } elseif ($case === 'dynamic') { $sum += crc32(wireDynamic('NN', $i, $i + 1)); }
        elseif ($case === 'unpack_named_star') {
            $values = wireReadNamed($many);
            $sum += $values['value1'] + $values['value16'];
        } elseif ($case === 'unpack_fixed') {
            $values = wireReadFixed($many);
            $sum += $values[1] + $values[16];
        } elseif ($case === 'unpack_little') {
            $values = wireReadLittle($little);
            $sum += $values['first'] + $values['second'];
        } elseif ($case === 'unpack_floats') {
            $values = wireReadFloats($floats);
            $sum += (int)(4 * ($values['a'] + $values['b'] + $values['c'] + $values['d']));
        } elseif ($case === 'unpack_floats_decode') {
            $values = wireReadFloats($floats);
            $sum += (int)$values['d'];
        } elseif ($case === 'unpack_floats_typed') {
            $values = wireReadFloats($floats);
            $a = (float)$values['a'];
            $b = (float)$values['b'];
            $c = (float)$values['c'];
            $d = (float)$values['d'];
            $sum += (int)(4 * ($a + $b + $c + $d));
        } elseif ($case === 'unpack_text') {
            $values = wireReadText($text);
            $sum += $values['size'] + $values['kind'] + crc32($values['body']);
        } elseif ($case === 'unpack_dynamic_star') {
            $values = wireReadDynamic('N*value', $many);
            $sum += $values['value1'] + $values['value16'];
        } else { throw new RuntimeException('Unknown binary format benchmark'); }
    }
    return $sum;
}

function wireCpu(): int
{
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}

function main(int $argc, array $argv): void
{
    $case = $argv[1];
    $iterations = (int)$argv[2];
    $length = (int)$argv[3];
    runWire($case, 16384, $length);
    $cpu = wireCpu();
    $start = hrtime(true);
    $checksum = runWire($case, $iterations, $length);
    $elapsed = hrtime(true) - $start;
    $cpu = wireCpu() - $cpu;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'length' => $length,
        'checksum' => $checksum, 'ns' => $elapsed, 'cpu_ns' => $cpu]), "\n";
}
