#!/usr/bin/env python3
"""Check paired capacity measurements and write raw results only to WORK."""
from pathlib import Path
import collections
import hashlib
import json
import statistics
import sys

work = Path(sys.argv[1]).resolve()
report = {
    'scope': 'Append-count predictions for simple for/foreach builders; literals and filtered loops are controls',
    'environment': {'php': '8.5.1 Release NTS', 'opcache': True, 'jit': False, 'gcc': '11.4 -O2, SDK Release',
                    'cpu_affinity': 2, 'cpu_quota': 4, 'memory_bytes': 4294967296, 'swap_bytes': 0,
                    'native_jobs': 1, 'scale': 16, 'warmup_appends': 'approximately 2097152',
                    'rounds_per_batch': 10, 'discard_round_zero': True, 'shared_host': True},
    'batches': {},
}
checksums = {}
for batch in ('a', 'b'):
    samples = collections.defaultdict(lambda: collections.defaultdict(dict))
    lines = (work / f'samples-{batch}.tsv').read_text().splitlines()
    assert len(lines) == 300
    for line in lines:
        round_number, engine, payload = line.split('\t', 2)
        row = json.loads(payload)
        key = (row['case'], row['size'], row['repeats'])
        assert engine in ('before', 'after', 'zend')
        assert int(round_number) not in samples[key][engine]
        checksums.setdefault(key, row['checksum'])
        assert row['checksum'] == checksums[key], (key, engine, row)
        samples[key][engine][int(round_number)] = row
    assert len(samples) == 10
    rows = []
    print('Batch', batch)
    for (case, size, repeats), engines in samples.items():
        assert set(engines) == {'before', 'after', 'zend'}
        assert all(set(rounds) == set(range(10)) for rounds in engines.values())
        cpu = {engine: statistics.median(rounds[i]['cpu_ns'] / 1e6 for i in range(1, 10)) for engine, rounds in engines.items()}
        wall = {engine: statistics.median(rounds[i]['ns'] / 1e6 for i in range(1, 10)) for engine, rounds in engines.items()}
        reduction = (1 - cpu['after'] / cpu['before']) * 100
        delta = (cpu['after'] / cpu['zend'] - 1) * 100
        rows.append({'case': case, 'size': size, 'repeats': repeats, 'cpu_ms': cpu, 'wall_ms': wall,
                     'reduction_percent': reduction, 'after_vs_zend_percent': delta, 'paired_after_wins': sum(engines['after'][i]['cpu_ns'] < engines['before'][i]['cpu_ns'] for i in range(1, 10))})
        print(f"{case:10s} n={size:6d} {cpu['before']:8.3f} {cpu['after']:8.3f} {cpu['zend']:8.3f} reduce={reduction:+7.2f}% vsZend={delta:+8.2f}%")
    report['batches'][batch] = rows
report['sha256'] = {str(p): hashlib.sha256(p.read_bytes()).hexdigest() for p in (
    work / 'before', work / 'after', work / 'before-sdk/lib/libphpx.so',
    work / 'before-sdk/include/phpx.h', work / 'before-compile-sdk-header.h',
    work.parent / 'phpx85nts/include/phpx.h', work.parent / 'phpx85nts/lib/libphpx.so')}
(work / 'results.json').write_text(json.dumps(report, indent=2) + '\n')
print('600 sample checksums agree across before/after/Zend')
