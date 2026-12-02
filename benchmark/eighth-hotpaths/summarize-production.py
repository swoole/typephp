#!/usr/bin/env python3
"""Validate production before/after samples; keep all results outside Git."""
import collections
import hashlib
import json
from pathlib import Path
import statistics
import sys

work = Path(sys.argv[1]).resolve()
checksums = {}
report = {
    'scope': 'Production empty-array values and packed array_fill',
    'environment': {'php': '8.5.1 Release NTS', 'opcache': True, 'jit': False,
                    'cpu_affinity': 2, 'cpu_quota': 4, 'memory_bytes': 4294967296,
                    'swap_bytes': 0, 'compiler_jobs': 1, 'gcc': '11.4 -O2, SDK Release',
                    'warmup': 1000, 'iterations': 1000000, 'rounds': 10,
                    'discard_round_zero': True, 'shared_host': True},
    'comparison': 'Preserved previous benchmark SDK versus current PHPX checkout plus optimization; includes existing SDK fixes',
    'batches': {},
}
for batch in ('a', 'b'):
    samples = collections.defaultdict(lambda: collections.defaultdict(dict))
    lines = (work / f'samples-{batch}.tsv').read_text().splitlines()
    assert len(lines) == 390
    for line in lines:
        round_number, engine, payload = line.split('\t', 2)
        engine = 'after' if engine == 'prototype' else engine
        row = json.loads(payload)
        case = row['case']
        assert row['iterations'] == 1000000
        assert engine in ('before', 'after', 'zend')
        assert int(round_number) not in samples[case][engine]
        checksums.setdefault(case, row['checksum'])
        assert row['checksum'] == checksums[case], (batch, case, engine, row)
        samples[case][engine][int(round_number)] = row
    assert len(samples) == 13
    rows = []
    print('Batch', batch)
    for case, engines in samples.items():
        assert set(engines) == {'before', 'after', 'zend'}
        assert all(set(rounds) == set(range(10)) for rounds in engines.values())
        cpu = {engine: statistics.median(rounds[i]['cpu_ns'] / 1e6 for i in range(1, 10)) for engine, rounds in engines.items()}
        wall = {engine: statistics.median(rounds[i]['ns'] / 1e6 for i in range(1, 10)) for engine, rounds in engines.items()}
        reduction = (1 - cpu['after'] / cpu['before']) * 100
        zend_delta = (cpu['after'] / cpu['zend'] - 1) * 100
        rows.append({'case': case, 'cpu_ms': cpu, 'wall_ms': wall, 'reduction_percent': reduction,
                     'after_vs_zend_percent': zend_delta, 'checksum': checksums[case]})
        print(f"{case:22s} {cpu['before']:8.3f} {cpu['after']:8.3f} {cpu['zend']:8.3f} reduce={reduction:7.2f}% vsZend={zend_delta:+7.2f}%")
    report['batches'][batch] = rows
report['sha256'] = {str(path): hashlib.sha256(path.read_bytes()).hexdigest() for path in (
    work / 'after', work / 'before-phpx/lib/libphpx.so', work / 'before-phpx/include/phpx.h', work.parent / 'eighth-audit/before',
    work / 'performance-phpx/lib/libphpx.so', work / 'performance-phpx/include/phpx.h')}
(work / 'production-results.json').write_text(json.dumps(report, indent=2) + '\n')
print('780 sample checksums match')
