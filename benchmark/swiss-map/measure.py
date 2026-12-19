"""Compare actual TypePHP programs and a matching Zend PHP array workload."""
import argparse
from collections import defaultdict
import csv
import os
from pathlib import Path
import statistics
import subprocess

OUT = Path(__file__).resolve().parent / 'artifacts'
ZEND = ['php', '-n', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit_buffer_size=0',
        '-d', 'opcache.file_update_protection=0']
SCALARS = ('packed', 'sparse', 'string')
RECORDS = ('object', 'native', 'mixed')
BACKENDS = ('std', 'swiss', 'std-reserved', 'swiss-reserved')


def measure(kind, n, reps, engine):
    args = [kind, str(n), str(reps)]
    triangular = n * (n + 1) // 2
    if kind == 'index':
        command = [*ZEND, OUT / 'index-zend.php'] if engine == 'zend' else [OUT / f'bench-index-{engine}']
        args = [str(n), str(reps)]
        expected = {op: (n + 1) * reps for op in ('existing', 'new', 'auto', 'local')}
        expected['create'] = triangular * reps
    elif kind in RECORDS:
        backend = engine.split('-')[0]
        command = [*ZEND, OUT / 'records-zend.php'] if engine == 'zend' else [OUT / f'bench-records-{backend}']
        args.append('1' if engine.endswith('-reserved') else '0')
        expected = {'full': (2 * triangular + n) * reps, 'build': n * reps,
                    'hit': triangular * reps, 'scan': triangular * reps}
    else:
        command = [*ZEND, OUT / 'zend.php'] if engine == 'zend' else [OUT / f'bench-{engine}']
        expected = {
            'events': 17 * n * reps,
            'grow': (2 * n + 1) * reps,
            'import': (2 * n + 1) * reps,
            'hit': triangular * reps,
            'miss': n * reps,
            'increment': n + 1 + 2 * reps,
            'scan': (triangular + n * reps) * reps,
            'churn': n * reps + reps * (reps + 1) // 2,
        }
    process = subprocess.run([*command, *args], text=True, capture_output=True, timeout=60)
    if process.returncode or process.stderr:
        raise RuntimeError((command, args, process.returncode, process.stdout, process.stderr))
    times = {}
    for line in process.stdout.splitlines():
        op, ns, value = line.split()
        if int(value) != expected.pop(op) or int(ns) <= 0:
            raise ValueError((command, args, line))
        times[op] = int(ns) / (n * reps * (4 if op == 'events' else 1))
    if expected:
        raise ValueError((command, args, expected))
    return times


def benchmark(kinds, prefix, engines):
    pairs = [('swiss', 'std'), ('swiss-reserved', 'std-reserved'),
             ('swiss', 'zend'), ('swiss-reserved', 'zend'), ('swiss-reserved', 'swiss')]
    pairs = [(a, b) for a, b in pairs if a in engines and b in engines]
    with (OUT / f'{prefix}runs.csv').open('w', newline='') as raw, \
            (OUT / f'{prefix}summary.csv').open('w', newline='') as summary:
        samples = csv.writer(raw)
        result = csv.writer(summary)
        samples.writerow(['kind', 'n', 'engine', 'round', 'op', 'ns'])
        result.writerow(['kind', 'n', 'op', *engines, *(f'{a}_vs_{b}_pct' for a, b in pairs)])
        for n in (16, 1024, 65536):
            reps = 131072 // n
            for kind in kinds:
                data = defaultdict(list)
                for r in range(13):
                    k = r % len(engines)
                    for engine in engines[k:] + engines[:k]:
                        for op, ns in measure(kind, n, reps, engine).items():
                            samples.writerow([kind, n, engine, r, op, ns])
                            if r:
                                data[op, engine].append(ns)
                for op in dict.fromkeys(op for op, _ in data):
                    times = {e: statistics.median(data[op, e]) for e in engines}
                    diffs = [(times[a] / times[b] - 1) * 100 for a, b in pairs]
                    result.writerow([kind, n, op, *[round(t, 3) for t in times.values()],
                                     *[round(p, 2) for p in diffs]])
                    print(kind, n, op, *(f'{x:.2f}' for x in [*times.values(), *diffs]), flush=True)
                raw.flush()
                summary.flush()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--group', choices=('index', 'records', 'scalars', 'all'), default='all')
    group = parser.parse_args().group
    cpu = int(os.getenv('TYPEPHP_BENCH_CPU', min(os.sched_getaffinity(0))))
    os.sched_setaffinity(0, {cpu})
    subprocess.run([*ZEND, '-r', 'exit(PHP_DEBUG || PHP_ZTS || !opcache_get_status(false)["opcache_enabled"] ? 1 : 0);'],
                   check=True)
    print('CPU', cpu, 'ns per element or event', flush=True)
    if group in ('index', 'all'):
        benchmark(('index',), 'index-', ('zend', 'std', 'swiss'))
    if group in ('records', 'all'):
        benchmark(RECORDS, 'records-', ('zend', *BACKENDS))
    if group in ('scalars', 'all'):
        benchmark(SCALARS, '', ('zend', 'array', *BACKENDS))
