#!/usr/bin/env python3
"""Summarize production samples; never build or execute native code."""
import collections
import hashlib
import json
import pathlib
import statistics
import sys

if not 3 <= len(sys.argv) <= 4:
    sys.exit('Usage: summarize-production.py WORK_DIRECTORY BASELINE_REPORT.json [OUTPUT_DIRECTORY]')
work = pathlib.Path(sys.argv[1])
output = pathlib.Path(sys.argv[3]) if len(sys.argv) == 4 else work
output.mkdir(parents=True, exist_ok=True)
root = pathlib.Path(__file__).resolve().parent
reference = json.loads(pathlib.Path(sys.argv[2]).read_text())
expected = {r['case']: r['checksum'] for r in reference['batches']['b']['results']}
result = {'environment': dict(reference['environment']), 'batches': {}}
result['environment'].update(production_changes=True, uncommitted=True)
for obsolete in ('binary_sha256', 'library_sha256', 'source_sha256', 'phpx_source_sha256', 'generated_source_sha256', 'prototype'):
    result['environment'].pop(obsolete, None)
result['environment']['library_sha256'] = {
    'before': hashlib.sha256((work / 'before-phpx/lib/libphpx.so').read_bytes()).hexdigest(),
    'after': hashlib.sha256((work.parent / 'phpx85nts/lib/libphpx.so').read_bytes()).hexdigest(),
}
result['environment']['binary_sha256'] = {
    e: hashlib.sha256((work / e).read_bytes()).hexdigest() for e in ('before', 'after')}
result['environment']['before_uses_preserved_library'] = True
result['environment']['measurement']['engine_order'] = 'round-robin before/after/zend rotation'
result['environment']['resources']['memory_peak_bytes'] = 2275659776
result['environment']['generated_source_sha256'] = {
    'before': hashlib.sha256((work.parent / 'fifth-audit/build/home/swoole/workspace/typephp/compiler/benchmark/fifth-hotpaths/benchmark.cc').read_bytes()).hexdigest(),
    'after': hashlib.sha256((work / 'build/home/swoole/workspace/typephp/compiler/benchmark/fifth-hotpaths/benchmark.cc').read_bytes()).hexdigest(),
}
result['environment']['production_phpx_source_sha256'] = {
    f: hashlib.sha256((root.parents[1] / '../phpx' / f).read_bytes()).hexdigest()
    for f in ('include/phpx.h', 'include/typephp_helper.h', 'src/core/variant.cc', 'src/typephp/typephp_property.cc')}
result['environment']['production_compiler_source_sha256'] = {
    f: hashlib.sha256((root.parents[1] / f).read_bytes()).hexdigest()
    for f in ('src/Parser/AssignOpTrait.php', 'src/Parser/BinaryOpTrait.php', 'src/Parser/PropertyAccessTrait.php', 'src/Parser/TypeConversionTrait.php')}
result['environment']['source_sha256'] = {
    f: hashlib.sha256((root / f).read_bytes()).hexdigest()
    for f in ('benchmark.php', 'run.php', 'project.yml', 'measure-production.sh', 'summarize-production.py')}
for batch in ('a', 'b'):
    raw = (work / ('final-' + batch + '.tsv')).read_text()
    samples = collections.defaultdict(lambda: collections.defaultdict(dict))
    for line in raw.splitlines():
        r, engine, data = line.split('\t', 2)
        data = json.loads(data)
        case = data['case']
        assert data['iterations'] == 1000000 and data['checksum'] == expected[case]
        assert int(r) not in samples[case][engine]
        samples[case][engine][int(r)] = data
    assert len(raw.splitlines()) == 450 and set(samples) == set(expected)
    rows = []
    for case in expected:
        for engine in ('before', 'after', 'zend'):
            assert set(samples[case][engine]) == set(range(10))
        cpu = {e: statistics.median(samples[case][e][r]['cpu_ns'] / 1e6 for r in range(1, 10)) for e in samples[case]}
        wall = {e: statistics.median(samples[case][e][r]['ns'] / 1e6 for r in range(1, 10)) for e in samples[case]}
        rows.append({'case': case, 'checksum': expected[case], 'cpu_ms': cpu, 'wall_ms': wall,
                     'time_reduction_percent': (1 - cpu['after'] / cpu['before']) * 100,
                     'after_vs_zend_percent': (cpu['after'] / cpu['zend'] - 1) * 100,
                     'before_vs_zend_percent': (cpu['before'] / cpu['zend'] - 1) * 100,
                     'paired_after_wins': sum(samples[case]['after'][r]['cpu_ns'] < samples[case]['before'][r]['cpu_ns'] for r in range(1, 10))})
    result['batches'][batch] = {'samples': 450, 'measured_rounds': 9, 'results': rows}
    (output / ('optimized-samples-' + batch + '.tsv')).write_text(raw)
result['limitations'] = ['CPU time; positive relative-to-Zend means slower.',
    'Two batches reuse the same binaries; shared host and layout variation remain.',
    'Microbenchmarks do not establish whole-application or cold-request gains.',
    'Integer stores, ordinary array reads, interpolation and instanceof are controls; their lowering is unchanged.']
(output / 'optimized-results-x86_64.json').write_text(json.dumps(result, indent=2) + '\n')
for row in result['batches']['b']['results']:
    c = row['cpu_ms']
    print(f"{row['case']:20s} {c['before']:7.3f} {c['after']:7.3f} {c['zend']:7.3f} {row['time_reduction_percent']:7.2f}% {row['after_vs_zend_percent']:+7.2f}%")
