#!/usr/bin/env python3
"""Audit substitutions only; build serially inside the authorized container."""
from pathlib import Path
import re
import shutil
import shlex
import subprocess
import sys

log = Path(sys.argv[1]).read_text().splitlines()
output = Path(sys.argv[2]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log if line.startswith('g++ -c ') and "/benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log if line.startswith("g++ '@") and ' -o ' in line)
original_source_argument = compile_command[2]
original_source = Path(original_source_argument)
original_object = compile_command[compile_command.index('-o') + 1]
source = original_source.read_text()


def function_body(name, transform):
    global source
    pattern = r'(php::(?:Array|Str|Int) php_' + name + r'\([^\n]*\) \{)\n(.*?)\n\}'
    def replace(match):
        return match[1] + '\n' + transform(match[2]) + '\n}'
    source, count = re.subn(pattern, replace, source, count=1, flags=re.S)
    assert count == 1, name


for name in ('eighthlocalpacked', 'eighthempty', 'eighthemptywrite'):
    def empty_slots(body):
        body = re.sub(r'(?m)^(\s*)php::Array (\w+);$', r'\1php::Array \2 = eighth_audit::emptyArray();', body)
        return body.replace('php::Array{}', 'eighth_audit::emptyArray()')
    function_body(name, empty_slots)
source = source.replace('php::fn::array_fill(', 'eighth_audit::arrayFill(')
function_body('eighthslice', lambda b: b.replace('php::fn::substr(value, offset, length)', 'eighth_audit::substring(value, offset, true, length)'))
function_body('eighthtail', lambda b: b.replace('php::fn::substr(value, offset)', 'eighth_audit::substring(value, offset, false, 0)'))
function_body('eighthhex', lambda b: '    return eighth_audit::bin2hex(value);')
# Place helpers after SDK and generated runtime declarations.
insert = list(re.finditer(r'^#include .+$', source, re.M))[-1].end()
source = source[:insert] + '\n#include "' + str(Path(__file__).resolve().parent / 'prototypes.h') + '"\n' + source[insert:]
# Add explicit, unchanged-layout factories in an external audit SDK header.
# Generic Variant/zval conversion constructors retain validation overhead and
# do not model the intended native factory. Never replace global Array().
sdk_include = next(Path(arg[2:]) for arg in compile_command if arg.startswith('-I') and (Path(arg[2:]) / 'phpx.h').is_file())
header = (sdk_include / 'phpx.h').read_text()
private = """class Array : public Variant {
    struct EmptyValueTag {};
    struct OwnedArrayTag {};
    explicit Array(EmptyValueTag) noexcept { ZVAL_EMPTY_ARRAY(&val); }
    Array(OwnedArrayTag, zend_array *array) noexcept { ZVAL_ARR(&val, array); }
"""
assert header.count('class Array : public Variant {') == 1
header = header.replace('class Array : public Variant {', private)
public = """    static Array emptyValue() noexcept { return Array(EmptyValueTag{}); }
    static Array adoptArray(zend_array *array) noexcept { return Array(OwnedArrayTag{}, array); }
    Array() {"""
header = header.replace('    Array() {', public, 1)
audit_sdk = output / 'sdk-include'
shutil.copytree(sdk_include, audit_sdk, dirs_exist_ok=True)
(audit_sdk / 'phpx.h').write_text(header)
# The old PCH contains the original class declaration. Preserve include order
# through the generated source's identical SDK includes, without loading it.
if '-include' in compile_command:
    index = compile_command.index('-include')
    del compile_command[index:index + 2]
compile_command.insert(2, '-I' + str(audit_sdk))

target_source = output / 'prototype.cc'
target_source.write_text(source)
compile_command[compile_command.index(original_source_argument)] = str(target_source)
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
