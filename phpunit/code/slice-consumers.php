<?php
namespace {
    function sliceUnpackHead(string $s): array|false { return unpack('Nvalue', substr($s, 0, 4)); }
    function sliceUnpackOffset(string $s, int $p): array|false { return unpack('Cvalue', substr($s, $p, 1)); }
    function sliceUnpackTail(string $s): array|false { return unpack('C*', substr($s, 2)); }
    function sliceUnpackBoundedStar(string $s): array|false { return unpack('C*', substr($s, 2, 4)); }
    function sliceUnpackShortBound(string $s): array|false { return unpack('Nvalue', substr($s, 0, 3)); }
    function sliceUnpackZeroSeek(string $s): array|false { return unpack('Ca/@0/Cb', substr($s, 0, 1)); }
    function sliceUnpackDynamic(string $s, string $f): array|false { return unpack($f, substr($s, 0, 4)); }
    function sliceUnpackEffect(string $s, int $p): array|false { return unpack('Cvalue', substr($s, $p++, 1)); }
    function sliceUnpackOuterOffset(string $s): array|false { return unpack('Cvalue', substr($s, 2), 1); }
    function directUnserialize(string $s): mixed { return unserialize($s); }
    function sliceUnserialize(string $s, array $options): mixed { return unserialize(substr($s, 2), $options); }
    function sliceUnserializeNull(string $s): mixed { return unserialize(substr($s, 2, null)); }
    function sliceUnserializeBounded(string $s): mixed { return unserialize(substr($s, 2, 99)); }
    function sliceUnserializeNegative(string $s): mixed { return unserialize(substr($s, 2, -2)); }
    function sliceUnserializeMixed(mixed $s): mixed { return unserialize(substr($s, 2)); }
    function sliceUnserializeNullable(string $s, ?int $n): mixed { return unserialize(substr($s, 2, $n)); }
    function sliceUnserializeNamed(string $s): mixed { return unserialize(data: substr($s, 2)); }
    function sliceJson(string $s): mixed { return json_decode(substr($s, 2), true); }

}
namespace SliceImported {
    use function unpack as parse;
    use function unserialize as decode;
    use function substr as cut;
    function packet(string $s): mixed { return decode(cut($s, 2)); }
    function binary(string $s): array|false { return parse('Cvalue', cut($s, 0, 1)); }
}
namespace SliceShadow {
    function substr(string $s, int $n): string { return 'null'; }
    function packet(string $s): mixed { return \unserialize(substr($s, 2)); }
}
