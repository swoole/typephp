#!/usr/bin/env python3
"""Benchmark-only substitutions. Build inside the authorized capped container."""
from pathlib import Path
import shlex
import subprocess
import sys

log = Path(sys.argv[1]).read_text().splitlines()
output = Path(sys.argv[2]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log if line.startswith('g++ -c ') and "/benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log if line.startswith("g++ '@") and ' -o ' in line)
source = Path(compile_command[compile_command.index('-c') + 1])
old_object = compile_command[compile_command.index('-o') + 1]
text = source.read_text()
for name, count in (('intdiv', 2), ('round', 1), ('is_finite', 1)):
    old = 'php::fn::' + name + '('
    new = 'typephp_sixth_audit::' + name + '('
    assert text.count(old) == count, (old, text.count(old))
    text = text.replace(old, new)
if '--semantic-probe' in sys.argv[3:]:
    # The current compiler falls back to the Zend call interface for the third
    # rounding-mode argument. Exercise the prospective native-Int-mode path
    # explicitly in the independent boundary probe, not in timed workloads.
    import re
    pattern = r'php::call\(get_persistent_func\(PersistentFuncId\{\d+\}, get_str\(\d+\)\), php::VarList\{value, precision, mode\}\)'
    text, count = re.subn(pattern, 'typephp_sixth_audit::round(value, precision, mode)', text)
    assert count == 1, count
# Equality and string comparisons stay unchanged controls: their application
# frequency was too low to justify another specialization in this round.
header = Path(__file__).resolve().with_name('prototypes.h')
new_source = output / 'prototype.cc'
new_source.write_text('#include "' + str(header) + '"\n' + text)
compile_command[compile_command.index('-c') + 1] = str(new_source)
compile_command[compile_command.index('-o') + 1] = str(output / 'prototype.o')
response = Path(link_command[1][1:]).read_text()
assert response.count(old_object) == 1
new_response = output / 'prototype.rsp'
new_response.write_text(response.replace(old_object, str(output / 'prototype.o')))
link_command[1] = '@' + str(new_response)
link_command[link_command.index('-o') + 1] = str(output / 'prototype')
(output / 'commands.txt').write_text(shlex.join(compile_command) + '\n' + shlex.join(link_command) + '\n')
if '--prepare-only' not in sys.argv[3:]:
    subprocess.run(compile_command, check=True)
    subprocess.run(link_command, check=True)
print('Prototype prepared:', output)
