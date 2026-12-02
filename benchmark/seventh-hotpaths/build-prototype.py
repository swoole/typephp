#!/usr/bin/env python3
"""Audit substitutions only; build serially inside the authorized container."""
from pathlib import Path
import re
import shlex
import subprocess
import sys

log = Path(sys.argv[1]).read_text().splitlines()
output = Path(sys.argv[2]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log if line.startswith('g++ -c ') and "/benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log if line.startswith("g++ '@") and ' -o ' in line)
original_source = Path(compile_command[2])
original_object = compile_command[compile_command.index('-o') + 1]
source = original_source.read_text()


def replace_body(name, body):
    global source
    pattern = r'(php::(?:Bool|Float|Int) php_' + name + r'\([^\n]+\) \{)\n.*?\n\}'
    source, count = re.subn(pattern, lambda m: m[1] + '\n    ' + body + '\n}', source, count=1, flags=re.S)
    assert count == 1, name


for function, helper in [('seventhflag', 'readBool'), ('seventhratio', 'readFloat'), ('seventhcount', 'countProperty')]:
    body = re.search(r'php::\w+ php_' + function + r'\([^)]*\) \{(.*?)\n\}', source, re.S).group(1)
    prop = re.search(r'get_persistent_prop\(PersistentPropertyId\{(\d+)\}, get_str\((\d+)\), get_str\((\d+)\)\)', body)
    assert prop, function
    offset = prop.group(0)
    ce = 'get_persistent_class(PersistentClassId{0}, get_str(' + prop[3] + '))'
    replace_body(function, 'return seventh_audit::' + helper + '(state, ' + offset + ', ' + ce + ', get_str(' + prop[2] + '));')
replace_body('seventhminfloat', 'return seventh_audit::minFloat(left, right);')
replace_body('seventhmaxfloat', 'return seventh_audit::maxFloat(left, right);')
replace_body('seventhclamp', 'return seventh_audit::maxFloat(0.0, seventh_audit::minFloat(value, maximum));')
replace_body('seventhmininteger', 'return left < right ? left : right;')
replace_body('seventhmaxinteger', 'return left > right ? left : right;')
# Place helpers after SDK and generated runtime declarations.
insert = list(re.finditer(r'^#include .+$', source, re.M))[-1].end()
source = source[:insert] + '\n#include "' + str(Path(__file__).resolve().parent / 'prototypes.h') + '"\n' + source[insert:]
target_source = output / 'prototype.cc'
target_source.write_text(source)
compile_command[2] = str(target_source)
compile_command[compile_command.index('-o') + 1] = str(output / 'prototype.o')
response_arg = next(arg for arg in link_command if arg.startswith('@'))
objects = Path(response_arg[1:]).read_text()
assert objects.count(original_object) == 1
response = output / 'prototype.rsp'
response.write_text(objects.replace(original_object, str(output / 'prototype.o')))
link_command[link_command.index(response_arg)] = '@' + str(response)
link_command[link_command.index('-o') + 1] = str(output / 'prototype')
(output / 'commands.txt').write_text(shlex.join(compile_command) + '\n' + shlex.join(link_command) + '\n')
subprocess.run(compile_command, check=True)
subprocess.run(link_command, check=True)
print('Prototype built:', output / 'prototype')
