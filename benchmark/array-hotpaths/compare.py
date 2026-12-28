"""Compare two compiled workloads with Zend PHP on the same host."""

import argparse
import statistics
import subprocess
from collections import defaultdict
from pathlib import Path


def run(command, iterations, expected):
    output = subprocess.check_output([*command, str(iterations)], text=True)
    samples = {}
    for line in output.splitlines():
        case, checksum, ns = line.split()
        if case in samples or int(ns) <= 0:
            raise ValueError(f"Invalid sample: {line}")
        samples[case] = (int(checksum), int(ns))
    if len(samples) != expected:
        raise ValueError(f"Expected {expected} cases, got {len(samples)}")
    return samples


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("before", type=Path)
    parser.add_argument("after", type=Path)
    parser.add_argument("--php", default="php")
    parser.add_argument("--workload", choices=("array-hotpaths", "row-batches", "string-batches", "row-functions",
                                              "object-rows", "row-predicates", "numeric-batches", "float-batches",
                                              "text-fields", "array-fields", "price-fields", "optional-strings",
                                              "integer-fields", "nested-fields", "column-fields", "string-chains",
                                              "row-choices", "row-matches", "row-switches", "row-lookups",
                                              "row-filters", "row-searches", "row-types", "list-filters",
                                              "path-tests", "split-tests", "row-counters", "group-totals",
                                              "group-stats", "group-updates", "string-maps", "string-joins",
                                              "row-formats", "row-appends", "split-fields", "row-projections",
                                              "column-projections", "row-destructuring", "split-lists", "table-searches",
                                              "filter-callbacks", "map-callbacks", "reduce-callbacks", "query-callbacks",
                                              "scalar-callbacks", "captured-callbacks", "sort-callbacks", "map-strings",
                                              "map-records", "map-labels", "map-captures", "map-choices",
                                              "type-callbacks", "string-callbacks", "map-pairs", "keyed-filters",
                                              "closure-callbacks", "reduce-captures", "length-callbacks",
                                              "count-callbacks", "key-callbacks", "membership-callbacks",
                                              "chain-callbacks", "lookup-callbacks", "split-callbacks",
                                              "split-size-callbacks", "search-callbacks", "string-metrics",
                                              "replace-callbacks", "join-callbacks",
                                              "aggregate-callbacks", "boundary-callbacks",
                                              "slice-callbacks", "transform-callbacks", "merge-callbacks",
                                              "key-set-callbacks", "row-array-pairs", "row-array-views",
                                              "row-boundaries", "endpoint-callbacks", "row-columns", "value-sets",
                                              "unique-rows", "value-filters", "assoc-filters", "row-regex",
                                              "regex-callbacks", "array-shapes", "row-shapes"),
                        default="array-hotpaths")
    parser.add_argument("--iterations", type=int)
    parser.add_argument("--rounds", type=int, default=9)
    args = parser.parse_args()
    driver = Path(__file__).resolve().parents[1] / args.workload / "run.php"
    expected = {"string-batches": 48, "price-fields": 32, "optional-strings": 48,
                "integer-fields": 48, "nested-fields": 48, "column-fields": 48,
                "string-chains": 48, "row-choices": 48, "row-matches": 40,
                "row-switches": 32, "row-lookups": 40, "row-filters": 40,
                "row-searches": 40, "row-types": 40, "list-filters": 40,
                "path-tests": 40, "split-tests": 40, "row-counters": 40, "group-totals": 40,
                "group-stats": 40, "group-updates": 40, "string-maps": 40,
                "string-joins": 40, "row-formats": 40, "row-appends": 40, "split-fields": 40,
                "row-projections": 40, "column-projections": 40, "row-destructuring": 40,
                "split-lists": 40, "table-searches": 40, "filter-callbacks": 40,
                "map-callbacks": 40, "reduce-callbacks": 40, "query-callbacks": 40,
                "scalar-callbacks": 40, "captured-callbacks": 40, "sort-callbacks": 40,
                "map-strings": 40, "map-records": 40, "map-labels": 40,
                "map-captures": 40, "map-choices": 40, "type-callbacks": 40,
                "string-callbacks": 40, "map-pairs": 40, "keyed-filters": 48,
                "closure-callbacks": 48, "reduce-captures": 40, "length-callbacks": 40,
                "count-callbacks": 40, "key-callbacks": 40, "membership-callbacks": 40,
                "chain-callbacks": 40, "lookup-callbacks": 40, "split-callbacks": 40,
                "split-size-callbacks": 40, "search-callbacks": 40, "string-metrics": 40,
                "replace-callbacks": 40, "join-callbacks": 40,
                "aggregate-callbacks": 40, "boundary-callbacks": 40,
                "slice-callbacks": 40, "transform-callbacks": 40, "merge-callbacks": 40,
                "key-set-callbacks": 40, "row-array-pairs": 40, "row-array-views": 40,
                "row-boundaries": 40, "endpoint-callbacks": 40, "row-columns": 40,
                "value-sets": 40, "unique-rows": 40, "value-filters": 40,
                "assoc-filters": 40, "row-regex": 40, "regex-callbacks": 40,
                "array-shapes": 40, "row-shapes": 40}.get(args.workload, 24)
    if args.iterations is None:
        args.iterations = 1_000_000 if args.workload == "array-hotpaths" else 15_625
    if args.iterations < 1 or args.rounds < 1:
        parser.error("rounds and iterations must be positive")

    commands = {
        "before": [args.before.resolve()],
        "after": [args.after.resolve()],
        "zend": [args.php, "-n", "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=0",
                 "-d", "opcache.file_update_protection=0", driver],
    }
    engines = list(commands)
    times = defaultdict(lambda: defaultdict(list))
    reference = None
    for index in range(args.rounds):
        start = index % len(engines)
        for engine in engines[start:] + engines[:start]:
            samples = run(commands[engine], args.iterations, expected)
            checks = {case: value for case, (value, _) in samples.items()}
            if reference is None:
                reference = checks
            elif checks != reference:
                raise ValueError(f"{engine} round {index + 1} differs: {checks.items() ^ reference.items()}")
            for case, (_, ns) in samples.items():
                times[case][engine].append(ns)

    print(f"{'case':<12} {'before ms':>10} {'after ms':>10} {'Zend ms':>10} {'before/Zend':>12} {'after/Zend':>12}")
    failed = []
    for case, results in times.items():
        before, after, zend = (statistics.median(results[key]) / 1e6 for key in engines)
        print(f"{case:<12} {before:10.2f} {after:10.2f} {zend:10.2f} {before/zend:12.3f} {after/zend:12.3f}")
        if after > 1.30 * zend:
            failed.append(case)
    if failed:
        raise SystemExit(f"Above 1.30x Zend: {', '.join(failed)}")


if __name__ == "__main__":
    main()
