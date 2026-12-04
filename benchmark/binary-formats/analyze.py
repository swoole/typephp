#!/usr/bin/env python3
"""Verify both complete benchmark batches against an independent byte oracle."""
import argparse
import collections
import json
import statistics
import struct
import zlib
from pathlib import Path

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("batches", type=Path, nargs=2)
args = parser.parse_args()
iterations = 1048576
expected = {}
for case, length in [("header", 16), ("packet", 16), ("packet", 256),
                     ("segments", 16), ("segments", 256), ("dynamic", 16)]:
    total = 0
    body = b"Q" * length
    for i in range(iterations):
        if case == "segments":
            packet = struct.pack(">IH", i, i & 65535) + body + struct.pack("<I", i) + body
        else:
            packet = struct.pack(">II", i, i + 1)
            if case == "packet":
                packet += body
        total += zlib.crc32(packet)
    expected[(case, length)] = total
expected[("unpack", 16)] = expected[("unpack_star", 16)] = iterations * (42 + 4096)

print("batch\tcase\tlength\tbefore_ms\tafter_ms\tzend_ms\tsaved_percent\tvs_zend_percent")
for batch in args.batches:
    data = collections.defaultdict(lambda: collections.defaultdict(list))
    seen = set()
    for line in batch.read_text().splitlines():
        round_number, engine, raw = line.split("\t")
        value = json.loads(raw)
        key = (value["case"], value["length"])
        identity = (int(round_number), engine, key)
        if identity in seen or value["checksum"] != expected[key] or value["iterations"] != iterations:
            raise ValueError(f"Invalid sample: {batch}: {identity}")
        seen.add(identity)
        data[key][engine].append(value["ns"])
    required = {(r, e, k) for r in range(10) for e in ("before", "after", "zend") for k in expected}
    if seen != required:
        raise ValueError(f"Incomplete batch: {batch}")
    for key, engines in data.items():
        median = {engine: statistics.median(values) for engine, values in engines.items()}
        row = [batch.name, *key, *(round(median[e] / 1e6, 3) for e in ("before", "after", "zend")),
               round(100 * (1 - median["after"] / median["before"]), 2),
               round(100 * (median["after"] / median["zend"] - 1), 2)]
        print("\t".join(map(str, row)))
print("Verified 480 samples against independent Python struct/zlib checksums; all rounds retained.")
