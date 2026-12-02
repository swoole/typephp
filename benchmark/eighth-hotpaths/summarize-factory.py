#!/usr/bin/env python3
"""Validate identical-binary interposition runs and record factory comparisons."""
import collections
import hashlib
import json
from pathlib import Path
import statistics
import sys

work = Path(sys.argv[1]).resolve()
digest = lambda file: hashlib.sha256(file.read_bytes()).hexdigest()
report = {'same_binary': digest(work / 'before'), 'compiler_flags': '-O3 -DNDEBUG -fPIC -std=c++17',
          'cases': ['fill_zero', 'fill_eight', 'fill_sixtyfour', 'fill_256'], 'batches': {},
          'library_sha256': {name: digest(work / ('fill-' + name + '.so')) for name in ('before', 'after', 'bulk')},
          'source_sha256': {name: digest(work / ('fill-' + name + '.cc')) for name in ('before', 'after', 'bulk')}}
expected = {'fill_zero': 0, 'fill_eight': 8000000, 'fill_sixtyfour': 64000000, 'fill_256': 256000000}
for variant in ('after', 'bulk'):
    report['batches'][variant] = {}
    for batch in ('a', 'b'):
        file = work / ('factory-' + variant + '-' + batch + '.tsv')
        if variant == 'after' and not file.exists():
            # Original allocation-only runs predate the variant filename.
            file = work / ('factory-' + batch + '.tsv')
        lines = file.read_text().splitlines()
        assert len(lines) == 120
        samples = collections.defaultdict(lambda: collections.defaultdict(dict))
        for line in lines:
            round_number, engine, payload = line.split('\t', 2)
            row = json.loads(payload)
            assert row['iterations'] == 1000000 and row['checksum'] == expected[row['case']]
            assert engine in ('before', 'prototype', 'zend') and int(round_number) not in samples[row['case']][engine]
            samples[row['case']][engine][int(round_number)] = row
        assert set(samples) == set(expected)
        result = []
        for case, engines in samples.items():
            assert set(engines) == {'before', 'prototype', 'zend'}
            assert all(set(rounds) == set(range(10)) for rounds in engines.values())
            cpu = {e: statistics.median(rounds[i]['cpu_ns'] / 1e6 for i in range(1, 10)) for e, rounds in engines.items()}
            wall = {e: statistics.median(rounds[i]['ns'] / 1e6 for i in range(1, 10)) for e, rounds in engines.items()}
            result.append({'case': case, 'cpu_ms': cpu, 'wall_ms': wall,
                           'reduction_percent': (1 - cpu['prototype'] / cpu['before']) * 100,
                           'prototype_vs_zend_percent': (cpu['prototype'] / cpu['zend'] - 1) * 100,
                           'paired_prototype_wins': sum(engines['prototype'][i]['cpu_ns'] < engines['before'][i]['cpu_ns'] for i in range(1, 10))})
        report['batches'][variant][batch] = result
(work / 'factory-results.json').write_text(json.dumps(report, indent=2) + '\n')
for variant, batches in report['batches'].items():
    for batch, rows in batches.items():
        print(variant, batch)
        for row in rows:
            print(row['case'], row['cpu_ms'], 'reduce=', round(row['reduction_percent'], 2), 'vsZend=', round(row['prototype_vs_zend_percent'], 2))
