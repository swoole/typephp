#!/usr/bin/env python3
"""Check complete audit rounds/checksums and print per-batch CPU medians.

Usage: summarize.py WORK
Raw data remains outside Git. Percentages are ratios within each batch.
"""
import collections
import hashlib
import json
import pathlib
import statistics
import sys

work = pathlib.Path(sys.argv[1])
ratios = {"byte_ord": 82.5, "byte_pair": 30701.25, "byte_equal": 0.125,
          "string_element": 38, "strict_integer": 0.125,
          "packed4_string": 4, "scalar_control": 7.5}
for batch in ("a", "b"):
    rows = (work / f"final-{batch}.tsv").read_text().splitlines()
    assert len(rows) == 280, (batch, len(rows))
    groups = collections.defaultdict(lambda: collections.defaultdict(list))
    pairs = collections.defaultdict(dict)
    keys = set()
    for line in rows:
        round_, engine, payload = line.split("\t")
        record = json.loads(payload)
        case = record["case"]
        assert engine in ("before", "storage", "fused", "zend"), engine
        key = (int(round_), engine, case)
        assert key not in keys and 0 <= key[0] < 10, key
        keys.add(key)
        assert record["checksum"] == record["iterations"] * ratios[case], record
        groups[case][engine].append(record["cpu_ns"] / 1e6)
        pairs[(round_, case)][engine] = record["cpu_ns"]
    print(f"Batch {batch}: all {len(rows)} checksums and round keys pass")
    print("case before_ms storage_ms fused_ms zend_ms storage_reduction fused_reduction before/Zend-1 fused/Zend-1 wins")
    for case, engines in groups.items():
        assert all(len(times) == 10 for times in engines.values()), case
        before, storage, fused, zend = [statistics.median(engines[e]) for e in ("before", "storage", "fused", "zend")]
        wins = sum(v["fused"] < v["before"] for (_, k), v in pairs.items() if k == case)
        print(f"{case} {before:.3f} {storage:.3f} {fused:.3f} {zend:.3f} "
              f"{(1-storage/before)*100:+.2f}% {(1-fused/before)*100:+.2f}% "
              f"{(before/zend-1)*100:+.2f}% {(fused/zend-1)*100:+.2f}% {wins}/10")

oracle = json.loads((work / "zend-semantics.json").read_text())
assert len(oracle) == 1023
for engine in ("before", "dispatch", "storage", "fused"):
    assert json.loads((work / f"{engine}-semantics.json").read_text()) == oracle, engine
    binary = work / engine / "ninth-hotpaths"
    print(engine, "sha256", hashlib.sha256(binary.read_bytes()).hexdigest())
print("All four native variants match 1023 complete Zend observations")
