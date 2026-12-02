#!/usr/bin/env python3
"""Prepare a reproducible semantic fixture outside Git; never build on the host."""
from pathlib import Path
import sys

source = Path(__file__).resolve().parent
work = Path(sys.argv[1]).resolve()
work.mkdir(parents=True, exist_ok=True)
benchmark = (source / 'benchmark.php').read_text().replace('function main(', 'function eighthBenchmarkMain(')
probe = (source / 'semantics.php').read_text()
# Keep the fill-return helper in the replaced benchmark translation unit.
function = 'function eighthFilled(int $start, int $count, mixed $value): array { return array_fill($start, $count, $value); }'
benchmark += '\n' + function + '\n'
probe = probe.replace(function + '\n', '')
(work / 'benchmark.php').write_text(benchmark)
(work / 'probe.php').write_text(probe)
(work / 'entry.php').write_text('<?php\nfunction main(): void { echo json_encode(eighthSemanticProbe()), "\\n"; }\n')
(work / 'project.yml').write_text('name: eighth_semantics\nbuild-mode: bin\nsources:\n  - ./benchmark.php\n  - ./probe.php\n  - ./entry.php\n')
(work / 'run.php').write_text('<?php\nrequire __DIR__."/benchmark.php";\nrequire __DIR__."/probe.php";\necho json_encode(eighthSemanticProbe()), "\\n";\n')
