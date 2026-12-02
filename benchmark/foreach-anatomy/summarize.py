#!/usr/bin/env python3
"""Validate every checksum and summarize rotating CPU-time samples."""
import collections
import json
import statistics
import sys

samples = collections.defaultdict(dict)
for line in open(sys.argv[1], encoding="utf-8"):
    round_id, engine, payload = line.rstrip().split("\t", 2)
    row = json.loads(payload)
    case, size, repeats = row["case"], row["size"], row["repeats"]
    if case == "scan":
        expected = repeats * size * (size - 1) // 2
    elif case == "math":
        expected = repeats * (3 * size * (size - 1) // 2 + size)
    elif case == "keys":
        expected = repeats * size * (size - 1)
    elif case in ("append", "append_int"):
        expected = repeats * (2 * size - 1)
    else:
        expected = repeats * (4 * size - 1)
    assert row["checksum"] == expected, (engine, row, expected)
    bucket = samples[case, size, engine]
    assert round_id not in bucket
    bucket[round_id] = row["cpu_ns"] / 1e6

engines = ("native", "base", "fused", "scalar", "zend")
print("case size native_ms base_ms fused_ms scalar_ms zend_ms native_vs_zend% fused_vs_base% scalar_vs_base% scalar_vs_zend%")
for case, size in sorted({(c, s) for c, s, e in samples}):
    buckets = [samples[case, size, engine] for engine in engines]
    assert all(set(bucket) == set(buckets[0]) for bucket in buckets)
    assert len(buckets[0]) >= 5, "Need at least five complete rotating rounds"
    native, base, fused, scalar, zend = [statistics.median(b.values()) for b in buckets]
    print(case, size, *(f"{x:.3f}" for x in (native, base, fused, scalar, zend)),
          *(f"{100 * (x / y - 1):+.2f}" for x, y in
            ((native, zend), (fused, base), (scalar, base), (scalar, zend))))
