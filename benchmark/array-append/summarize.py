#!/usr/bin/env python3
"""Validate the four-way production comparison and retain its controls."""
import collections
import json
import statistics
import sys

engines = ("before", "library", "header", "after", "zend")
for filename in sys.argv[1:]:
    samples = collections.defaultdict(dict)
    for line in open(filename, encoding="utf-8"):
        round_id, engine, payload = line.rstrip().split("\t", 2)
        assert engine in engines
        row = json.loads(payload)
        case, size = row["case"], row["size"]
        if "kind" in row:
            key = (case, row["kind"], row["shape"], size)
            if case == "keys":
                expected = size + ((size + 1) // 2 if row["shape"] == "mixed" else size)
            elif case == "reduce":
                assert row["shape"] == "packed"
                expected = size * size // 2 if row["kind"] == "float" else size * (size - 1) // 2
            else:
                assert case in ("scan", "copy", "map")
                expected = size
        else:
            key = (case, "capacity", "packed", size)
            assert case in ("for", "foreach")
            expected = size + 1
        assert row["checksum"] == expected * row["repeats"], (engine, row, expected)
        bucket = samples[key + (engine,)]
        assert round_id not in bucket
        bucket[round_id] = row["cpu_ns"] / 1e6
    print("case kind shape size before_ms library_ms header_ms after_ms zend_ms reduction% after_vs_zend% before_iqr% after_iqr%")
    for key in sorted({k[:-1] for k in samples}):
        groups = [samples[key + (engine,)] for engine in engines]
        assert len(groups[0]) >= 5
        assert all(set(group) == set(groups[0]) for group in groups)
        medians = [statistics.median(group.values()) for group in groups]
        before, library, header, after, zend = medians
        spreads = []
        for group in (groups[0], groups[3]):
            q = statistics.quantiles(group.values(), n=4, method="inclusive")
            spreads.append(100 * (q[2] - q[0]) / statistics.median(group.values()))
        print(*key, *(f"{x:.3f}" for x in medians),
              f"{100 * (1 - after / before):+.2f}",
              f"{100 * (after / zend - 1):+.2f}",
              *(f"{x:.2f}" for x in spreads))
