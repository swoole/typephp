<?php

const WIRE_FORMAT = 'NN';

function wirePack(int $a, int $b): string { return pack('NN', $a, $b); }
function wirePacket(int $a, int $b, string $body): string { return pack('NN', $a, $b) . $body; }
function wireSegments(int $a, int $b, string $str1, string $str2): string
{
    return pack('N', $a) . pack('n', $b) . $str1 . pack('V', $a) . $str2;
}
function wireOtherFunction(int $a, string $body): string { return pack('N', $a) . strtolower($body); }
function wireConstant(int $a, int $b): string { return pack(WIRE_FORMAT, $a, $b); }
function wireMixed(mixed $a, mixed $b): string { return pack('NN', $a, $b); }
function wireDynamic(string $format, int $a, int $b): string { return pack($format, $a, $b); }
function wireExpression(int $a, int $b): string { return pack('N' . 'N', $a, $b); }
function wireUnpack(string $data): array|false { return unpack('Nfirst/Nsecond', $data); }
function wireUnpackStar(string $data): array|false { return unpack('N*value', $data); }
function wireUnpackDynamic(string $format, string $data): array|false { return unpack($format, $data); }
function wirePadding(int $value): string { return pack('Cx1024', $value); }
function wireText(string $data): string { return pack('a*Z*', $data, $data); }


class WireFormat { public const string HEADER = 'NN'; }
function wireClassConstant(int $a, int $b): string { return pack(WireFormat::HEADER, $a, $b); }
function wireValueExpression(int $a): string { return pack('N', $a + 1); }

function wireUnpackDuplicate(string $data): array|false { return unpack('Na/Na', $data); }
function wireUnpackNumeric(string $data): array|false { return unpack('a*1', $data); }
function wireUnpackLeadingZero(string $data): array|false { return unpack('a*01', $data); }
function wireUnpackNarrow(string $data): array|string { return unpack('Nfield', $data); }
function wireUnpackDynamicNarrow(string $format, string $data): array|false { return unpack($format, $data); }

function wireUnpackBytes(string $data): array|false { return unpack('C4', $data); }
function wireUnpackLongs(string $data): array|false { return unpack('N8', $data); }
function wireUnpackFloats(string $data): array|false { return unpack('g4', $data); }
function wireUnpackText(string $data): array|false { return unpack('a*', $data); }
function wireUnpackCursor(string $data): array|false { return unpack('x/C0/@1/C4/X2', $data); }
function wireUnpackOverlap(string $data): array|false { return unpack('C4/C2', $data); }
function wireUnpackUnnamedStar(string $data): array|false { return unpack('C*', $data); }
function wireUnpackNamedBytes(string $data): array|false { return unpack('C4value', $data); }
function wireUnpackEmpty(string $data): array|false { return unpack('C0', $data); }
