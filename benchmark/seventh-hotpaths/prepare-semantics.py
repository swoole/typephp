#!/usr/bin/env python3
"""Prepare an external multi-file semantic fixture; never compile on the host."""
from pathlib import Path
import sys

source = Path(__file__).resolve().parent
work = Path(sys.argv[1]).resolve()
work.mkdir(parents=True, exist_ok=True)
benchmark = (source / 'benchmark.php').read_text().replace('function main(', 'function seventhBenchmarkMain(')
(work / 'benchmark.php').write_text(benchmark)
(work / 'probe.php').write_bytes((source / 'semantics.php').read_bytes())
(work / 'entry.php').write_text('<?php\nfunction main(): void { echo json_encode(seventhProbe()), "\\n"; }\n')
(work / 'project.yml').write_text('name: seventh_semantics\nbuild-mode: bin\nsources:\n  - ./benchmark.php\n  - ./probe.php\n  - ./entry.php\n')
runner = '<?php\nrequire __DIR__."/benchmark.php";\nrequire __DIR__."/probe.php";\necho json_encode(seventhProbe()), "\\n";\n'
(work / 'run.php').write_text(runner)
for name in ('Min', 'Max'):
    function = name.lower()
    benchmark = benchmark.replace(
        f'function seventh{name}Float(float $left, float $right): float {{ return {function}($left, $right); }}',
        f"function seventh{name}Float(float $left, float $right): float {{ return seventhRegularCall('{function}', $left, $right); }}")
benchmark += '\nfunction seventhRegularCall(string $function, float $left, float $right): float { return $function($left, $right); }\n'
(work / 'regular-benchmark.php').write_text(benchmark)
(work / 'run-regular.php').write_text(runner.replace('/benchmark.php', '/regular-benchmark.php'))
