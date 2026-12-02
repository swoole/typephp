#!/usr/bin/env python3
"""Rebuild the same generated C++ with the preserved old SDK, inside Docker."""
from pathlib import Path
import shlex
import subprocess
import sys

if len(sys.argv) != 4:
    sys.exit('Usage: build-production-baseline.py NEW_BUILD.log OLD_SDK OUTPUT_DIRECTORY')
log = Path(sys.argv[1]).read_text().splitlines()
sdk = Path(sys.argv[2]).resolve()
output = Path(sys.argv[3]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log if line.startswith('g++ -c ') and "/benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log if line.startswith("g++ '@") and ' -o ' in line)
old_object = compile_command[compile_command.index('-o') + 1]
compile_command[compile_command.index('-o') + 1] = str(output / 'baseline.o')
# Resolve relative PHPX includes against the old header tree. Reuse the PCH
# source, without its new-SDK precompiled artifact, to preserve header order.
compile_command.insert(2, '-I' + str(sdk / 'include'))
pch_index = compile_command.index('-include') + 1
pch = output / 'baseline-pch.hpp'
pch.write_text(Path(compile_command[pch_index]).read_text())
compile_command[pch_index] = str(pch)
response = Path(link_command[1][1:]).read_text()
assert response.count(old_object) == 1
new_response = output / 'baseline.rsp'
new_response.write_text(response.replace(old_object, str(output / 'baseline.o')))
link_command[1] = '@' + str(new_response)
link_command.insert(2, '-L' + str(sdk / 'lib'))
link_command[link_command.index('-o') + 1] = str(output / 'before')
(output / 'baseline-commands.txt').write_text(shlex.join(compile_command) + '\n' + shlex.join(link_command) + '\n')
subprocess.run(compile_command, check=True)
subprocess.run(link_command, check=True)
print('Baseline rebuilt from identical generated C++:', output / 'before')
