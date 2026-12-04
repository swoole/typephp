#!/usr/bin/env python3
"""Validate both complete protocol batches and report their separate medians."""
import collections
import functools
import json
import pathlib
import statistics
import sys
import zlib

work = pathlib.Path(sys.argv[1])
engines = ('before', 'prototype', 'zend')
cases = [('chr_int', 256), ('chr_mixed', 256)] + [
    (case, length) for case in ('encode', 'append', 'xor') for length in (32, 256, 4096)]

expected = [format(i, '02x') for i in range(256) for _ in range(2)] + ['TypeError'] * 7
for length in (4, 32, 256, 4096):
    expected += [bytes((i + 127) & 255 for i in range(length)).hex(),
                 bytes(length).hex(), (bytes(x ^ 165 for x in (0, 127, 128, 255)) * (length // 4)).hex()]
for engine in engines:
    assert json.loads((work / (engine + '-semantics.json')).read_text()) == expected, engine
assert len(expected) == 531
before_diagnostics = (work / 'before-diagnostics.txt').read_text()
assert before_diagnostics == (work / 'prototype-diagnostics.txt').read_text()
assert before_diagnostics.count('diagnostic:8192') == 4
assert (work / 'zend-diagnostics.txt').read_text().count('diagnostic:8192') == 8
print('531 semantic observations match Python and all three engines.')
print('Known existing PHP 8.5 gap: native chr omits 4 deprecations; mixed preserves all 4.')


@functools.lru_cache(None)
def checksum(case, count, length):
    if case in ('chr_int', 'chr_mixed'):
        values = list(range(256)) if case == 'chr_int' else [0, 1, 31, 63, 64, 127, 128, 192, 254, 255]
        cycles, rest = divmod(count, len(values))
        return cycles * sum(values) + sum(values[:rest])
    frames = count // length
    if case == 'append':
        return frames * zlib.crc32(b'Q' * length)
    values = []
    for seed in range(256):
        packet = (bytes((i + seed) & 255 for i in range(length)) if case == 'encode'
                  else bytes(x ^ seed for x in (0, 127, 128, 255)) * (length // 4))
        values.append(zlib.crc32(packet))
    cycles, rest = divmod(frames, 256)
    return cycles * sum(values) + sum(values[:rest])


for batch in ('a', 'b'):
    rows = collections.defaultdict(list)
    keys = set()
    lines = (work / ('final-' + batch + '.tsv')).read_text().splitlines()
    for line in lines:
        round_text, engine, raw = line.split('\t')
        value = json.loads(raw)
        case, length = value['case'], value['length']
        key = (int(round_text), engine, case, length)
        assert key not in keys, key
        keys.add(key)
        assert value['bytes'] == 4194304
        assert value['checksum'] == checksum(case, value['bytes'], length), (batch, key, value)
        assert value['cpu_ns'] > 0 and value['ns'] > 0
        rows[case, length, engine].append(value['cpu_ns'] / 1e6)
    assert keys == {(r, e, c, l) for r in range(10) for e in engines for c, l in cases}
    assert len(lines) == 330
    print('\nBatch', batch, ': all 330 checksums and keys valid')
    print('| Case | Frame bytes | Before ms | Prototype ms | Zend ms | Before/Zend | Prototype/Zend | Time saved |')
    print('|---|---:|---:|---:|---:|---:|---:|---:|')
    for case, length in cases:
        before, prototype, zend = [statistics.median(rows[case, length, engine]) for engine in engines]
        print(f'| {case} | {length} | {before:.3f} | {prototype:.3f} | {zend:.3f} | '
              f'{(before / zend - 1) * 100:+.2f}% | {(prototype / zend - 1) * 100:+.2f}% | '
              f'{(1 - prototype / before) * 100:.2f}% |')
