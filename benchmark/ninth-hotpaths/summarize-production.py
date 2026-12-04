#!/usr/bin/env python3
"""Validate complete before/after/Zend production measurements outside Git."""
import collections
import functools
import json
import pathlib
import statistics
import sys
import zlib

work = pathlib.Path(sys.argv[1])
cases = [(c, 256) for c in ('byte_ord', 'byte_pair', 'byte_equal', 'chr_int', 'chr_mixed')]
cases += [(c, n) for c in ('encode', 'append', 'xor') for n in (32, 256, 4096)]
engines = ('before', 'after', 'zend')

ord_expected = []
for i in range(256):
    ord_expected += [i, i]
    if i < 255:
        word = i | ((i + 1) << 8)
        ord_expected += [word, word]
ord_expected.append(255)
assert len(ord_expected) == 1023
assert json.loads((work / 'after-ord-semantics.json').read_text()) == ord_expected
chr_expected = [format(i, '02x') for i in range(256) for _ in range(2)] + ['TypeError'] * 7
for length in (4, 32, 256, 4096):
    chr_expected += [bytes((i + 127) & 255 for i in range(length)).hex(), bytes(length).hex(),
                     (bytes(x ^ 165 for x in (0, 127, 128, 255)) * (length // 4)).hex()]
assert len(chr_expected) == 531
assert json.loads((work / 'after-chr-semantics.json').read_text()) == chr_expected
assert (work / 'after-chr-diagnostics.txt').read_text().count('diagnostic:8192') == 8


@functools.lru_cache(None)
def checksum(case, count, length):
    if case in ('byte_ord', 'byte_pair', 'byte_equal'):
        values = (list(b'Qz\x00\xff1234') if case == 'byte_ord'
                  else [1, 0, 0, 0, 0, 0, 0, 0] if case == 'byte_equal'
                  else [ord('Q') | (ord('z') << 8), 65280, 49 | (50 << 8), 51 | (52 << 8)])
        cycles, rest = divmod(count, len(values))
        return cycles * sum(values) + sum(values[:rest])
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


print('1023 ord and 531 chr observations match independent Python oracles.')
for batch in ('a', 'b'):
    lines = (work / ('final-' + batch + '.tsv')).read_text().splitlines()
    keys = set()
    rows = collections.defaultdict(list)
    for line in lines:
        round_text, engine, raw = line.split('\t')
        value = json.loads(raw)
        case, length = value['case'], value.get('length', 256)
        key = (int(round_text), engine, case, length)
        assert key not in keys, key
        keys.add(key)
        count = value.get('bytes', value.get('iterations'))
        assert count == 4194304
        assert value['checksum'] == checksum(case, count, length), (batch, key, value)
        assert value['cpu_ns'] > 0 and value['ns'] > 0
        rows[case, length, engine].append(value['cpu_ns'] / 1e6)
    assert len(lines) == 420
    assert keys == {(r, e, c, n) for r in range(10) for e in engines for c, n in cases}
    print('\nBatch', batch, ': all 420 keys and checksums valid')
    print('| Case | Frame bytes | Before ms | After ms | Zend ms | Saved | Before/Zend | After/Zend |')
    print('|---|---:|---:|---:|---:|---:|---:|---:|')
    for case, length in cases:
        before, after, zend = [statistics.median(rows[case, length, e]) for e in engines]
        print(f'| {case} | {length} | {before:.3f} | {after:.3f} | {zend:.3f} | '
              f'{(1 - after / before) * 100:.2f}% | {(before / zend - 1) * 100:+.2f}% | '
              f'{(after / zend - 1) * 100:+.2f}% |')
