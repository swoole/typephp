#!/usr/bin/env python3
"""Verify all unpack benchmark samples and report elapsed-time median ratios."""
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
expected = dict.fromkeys(["unpack", "unpack_star", "unpack_named_star", "unpack_fixed",
                          "unpack_little", "unpack_dynamic_star"], iterations * (42 + 4096))
floats = struct.unpack("<f", bytes.fromhex("0000a03f")) + struct.unpack(">f", bytes.fromhex("40200000"))
floats += struct.unpack("<d", bytes.fromhex("0000000000000e40")) + struct.unpack(">d", bytes.fromhex("4012000000000000"))
expected["unpack_floats"] = expected["unpack_floats_typed"] = iterations * int(4 * sum(floats))
expected["unpack_floats_decode"] = iterations * int(floats[-1])
expected["unpack_text"] = iterations * (32 + 7 + zlib.crc32(b"B" * 32))
expected["header"] = sum(zlib.crc32(struct.pack(">II", i, i + 1)) for i in range(iterations))
print("batch\tcase\tbefore_ms\tafter_ms\tzend_ms\tsaved_percent\tvs_zend_percent")
for batch in args.batches:
    data = collections.defaultdict(lambda: collections.defaultdict(list))
    seen = set()
    for line in batch.read_text().splitlines():
        round_number, engine, raw = line.split("\t")
        value = json.loads(raw)
        case = value["case"]
        identity = (int(round_number), engine, case)
        if (identity in seen or value["checksum"] != expected[case] or value["iterations"] != iterations
                or value["length"] != 16 or value["ns"] <= 0 or value["cpu_ns"] <= 0):
            raise ValueError(f"Invalid sample: {batch}: {identity}")
        seen.add(identity)
        data[case][engine].append(value["ns"])
    required = {(r, e, c) for r in range(10) for e in ("before", "after", "zend") for c in expected}
    if seen != required:
        raise ValueError(f"Incomplete batch: {batch}")
    for case, engines in data.items():
        median = {engine: statistics.median(values) for engine, values in engines.items()}
        row = [batch.name, case, *(round(median[e] / 1e6, 3) for e in ("before", "after", "zend")),
               round(100 * (1 - median["after"] / median["before"]), 2),
               round(100 * (median["after"] / median["zend"] - 1), 2)]
        print("\t".join(map(str, row)))
print("Verified 660 samples against independent Python struct/zlib checksums; all rounds retained.")
