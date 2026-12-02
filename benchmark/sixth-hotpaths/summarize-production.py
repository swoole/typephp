#!/usr/bin/env python3
"""Validate measurements and write raw/summary data to the external workdir."""
import collections
import hashlib
import json
from pathlib import Path
import statistics
import sys

if len(sys.argv) != 2:
    sys.exit('Usage: summarize-production.py WORK_DIRECTORY')
work = Path(sys.argv[1]).resolve()
source = Path(__file__).resolve().parent
digest = lambda path: hashlib.sha256(path.read_bytes()).hexdigest()
report = {
    'scope': 'Production PHPX native intdiv/round overloads, no compiler dispatch changes',
    'environment': {
        'php': '8.5.1 Release NTS', 'phpx': 'Release', 'compiler': 'GCC 11.4 -O2 C++17, no LTO',
        'opcache_enabled': True, 'jit_enabled': False, 'cpu_quota': 4, 'cpu_affinity': 2,
        'memory_max_bytes': 4294967296, 'swap_max_bytes': 0, 'native_compiler_jobs': 1,
        'shared_host': True, 'warmup_iterations': 1000, 'iterations': 1000000,
        'rounds_per_batch': 10, 'discard_round_zero': True, 'two_batches_reuse_binaries': True,
    },
    'source_sha256': {path.name: digest(path) for path in source.iterdir() if path.is_file() and path.suffix in ('.php', '.h', '.py', '.yml', '.sh')},
    'binary_sha256': {'before': digest(work / 'before'), 'after': digest(work / 'after')},
    'phpx_library_sha256': {
        'before': digest(work / 'before-phpx/lib/libphpx.so'),
        'after': digest(work.parent / 'phpx85nts/lib/libphpx.so'),
    },
    'phpx_math_header_sha256': {
        'before': digest(work / 'before-phpx/include/std/math.h'),
        'after': digest(work.parent / 'phpx85nts/include/std/math.h'),
    },
    'phpx_math_source_sha256': {
        'before': digest(work / 'before-phpx/src/std/math.cc'),
        'after': digest(work.parent / 'phpx85nts/src/std/math.cc'),
    },
    'baseline_uses_identical_cpp_and_other_link_objects': True,
    'generated_source_sha256': {
        'before': digest(work / 'build/home/swoole/workspace/typephp/compiler/benchmark/sixth-hotpaths/benchmark.cc'),
        'after': digest(work / 'build/home/swoole/workspace/typephp/compiler/benchmark/sixth-hotpaths/benchmark.cc'),
    },
    'batches': {},
}
expected = {row['case']: row['checksum'] for row in json.loads((work.parent / 'sixth-audit/results.json').read_text())['batches']['b']['rows']}
for batch in ('a', 'b'):
    samples = collections.defaultdict(lambda: collections.defaultdict(dict))
    lines = (work / ('samples-' + batch + '.tsv')).read_text().splitlines()
    assert len(lines) == 390, len(lines)
    for line in lines:
        round_number, engine, payload = line.split('\t', 2)
        row = json.loads(payload)
        case = row['case']
        assert row['iterations'] == 1000000
        assert engine in ('before', 'after', 'zend')
        assert int(round_number) not in samples[case][engine]
        assert expected[case] == row['checksum'], (batch, case, engine, row)
        samples[case][engine][int(round_number)] = row
    assert set(samples) == set(expected)
    rows = []
    for case, engines in samples.items():
        assert set(engines) == {'before', 'after', 'zend'}
        assert all(set(rounds) == set(range(10)) for rounds in engines.values())
        cpu = {engine: statistics.median(rounds[i]['cpu_ns'] / 1e6 for i in range(1, 10)) for engine, rounds in engines.items()}
        wall = {engine: statistics.median(rounds[i]['ns'] / 1e6 for i in range(1, 10)) for engine, rounds in engines.items()}
        rows.append({
            'case': case, 'checksum': expected[case], 'cpu_ms': cpu, 'wall_ms': wall,
            'reduction_percent': (1 - cpu['after'] / cpu['before']) * 100,
            'before_vs_zend_percent': (cpu['before'] / cpu['zend'] - 1) * 100,
            'after_vs_zend_percent': (cpu['after'] / cpu['zend'] - 1) * 100,
            'paired_after_wins': sum(engines['after'][i]['cpu_ns'] < engines['before'][i]['cpu_ns'] for i in range(1, 10)),
        })
    report['batches'][batch] = {'samples': len(lines), 'rows': rows}
usage = json.loads((work.parent / 'sixth-audit/usage.json').read_text())
totals = collections.defaultdict(lambda: {'total': 0, 'in_loop': 0})
for label, data in usage.items():
    assert not data['errors'], (label, data['errors'])
    if label != 'compiler':
        for pattern, count in data['patterns'].items():
            for key in ('total', 'in_loop'):
                totals[pattern][key] += count[key]
report['frequency'] = {'application_files': sum(data['files'] for label, data in usage.items() if label != 'compiler'), 'compiler_files': usage['compiler']['files'], 'application_patterns': dict(totals)}
report['limits'] = [
    'Source frequencies are syntax counts, not runtime profiles or proven C++ ABI eligibility.',
    'Mixed/array inputs currently keep Zend call fallback; native overload gains must not be applied to all occurrences.',
    'Native round keeps shared validation/algorithm out of line in PHPX math.cc.',
    'Two batches are process-CPU microbenchmarks of the same binaries on a shared host, not whole-application gains.',
    'Finiteness, comparisons and other controls are unchanged; their variation is not an optimization gain.',
]
(work / 'results.json').write_text(json.dumps(report, indent=2) + '\n')
for batch, data in report['batches'].items():
    print('Batch', batch)
    for row in data['rows']:
        cpu = row['cpu_ms']
        print(f"{row['case']:22s} {cpu['before']:8.3f} {cpu['after']:8.3f} {cpu['zend']:8.3f} reduce={row['reduction_percent']:7.2f}% vsZend={row['after_vs_zend_percent']:+7.2f}% wins={row['paired_after_wins']}/9")
