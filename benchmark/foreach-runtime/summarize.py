#!/usr/bin/env python3
"""Check result counts and compare complete production libraries, not probes."""
import collections
import json
import statistics
import sys

samples = collections.defaultdict(dict)
for line in open(sys.argv[1], encoding="utf-8"):
    round_id, engine, payload = line.rstrip().split("\t", 2)
    row = json.loads(payload)
    case, kind, shape, size = (row[k] for k in ("case", "kind", "shape", "size"))
    expected = size
    if case == "keys":
        expected += (size + 1) // 2 if shape == "mixed" else size
    elif case == "filter":
        expected = (size + 1) // 2
    elif case == "assign":
        expected = 1
    elif case == "control":
        expected = size * (size + 1) // 2
    elif case == "reduce":
        assert shape == "packed"
        expected = size * (size - 1) // 2 if kind == "int" else size * size // 2
    assert row["checksum"] == expected * row["repeats"], (engine, row, expected)
    bucket = samples[case, kind, shape, size, engine]
    assert round_id not in bucket
    bucket[round_id] = (row["cpu_ns"] / 1e6, row["wall_ns"] / 1e6)

print("case kind shape size before_ms after_ms zend_ms reduction% after_vs_zend% before_iqr% after_iqr%")
for key in sorted({k[:-1] for k in samples}):
    groups = [samples[key + (engine,)] for engine in ("before", "after", "zend")]
    assert len(groups[0]) >= 5
    assert all(set(g) == set(groups[0]) for g in groups)
    before, after, zend = [statistics.median(r[0] for r in group.values()) for group in groups]
    spreads = []
    for group in groups[:2]:
        values = [r[0] for r in group.values()]
        q = statistics.quantiles(values, n=4, method="inclusive")
        spreads.append(100 * (q[2] - q[0]) / statistics.median(values))
    print(*key, *(f"{x:.3f}" for x in (before, after, zend)),
          f"{100 * (1 - after / before):+.2f}", f"{100 * (after / zend - 1):+.2f}",
          *(f"{x:.2f}" for x in spreads))
