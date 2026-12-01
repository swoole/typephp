#!/usr/bin/env python3
"""Prepare/build benchmark-only substitutions. Native work requires the capped container."""
import pathlib
import shlex
import subprocess
import sys

log = pathlib.Path(sys.argv[1]).read_text().splitlines()
output = pathlib.Path(sys.argv[2]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next((shlex.split(line) for line in log
                        if line.startswith('g++ -c ') and "/benchmark.cc'" in line), None)
if compile_command is None:
    raise SystemExit('No benchmark compile command in log; use a fresh build directory or retain the original verbose build log.')
link_command = next(shlex.split(line) for line in log
                    if line.startswith("g++ '@") and ' -o ' in line)
source = pathlib.Path(compile_command[compile_command.index('-c') + 1])
original_object = compile_command[compile_command.index('-o') + 1]
text = source.read_text()
replacements = {
    'php::toInt(values.get(get_str(0)))': 'typephp_fifth_audit::readIntegerLiteral(values, get_str(0))',
    'php::toInt(values.get(key))': 'typephp_fifth_audit::readInteger(values, key)',
    '((php::Var(value)) + (php::Var(delta)))': '((php::Var(value)) + (delta))',
    '((php::Var(value)) < (php::Var(limit)))': '((php::Var(value)) < (limit))',
    '((php::Var(tmp_var_0)) < (php::Var(limit)))': '((php::Var(tmp_var_0)) < (limit))',
    'php::instanceOf(value, get_persistent_class(PersistentClassId{0}, get_str(1)))':
        'typephp_fifth_audit::instanceOf(value, get_persistent_class(PersistentClassId{0}, get_str(1)))',
}
for before, after in replacements.items():
    expected = 2 if before == 'php::toInt(values.get(key))' else 1
    assert text.count(before) == expected, (before, text.count(before))
    text = text.replace(before, after)
import re
pattern = r'box\.attr\((get_persistent_prop\(PersistentPropertyId\{\d+\}, get_str\(\d+\), (get_str\(\d+\))\)), php::AttrMode::Update\) = value;'
text, count = re.subn(pattern, lambda m: 'typephp_fifth_audit::writeScalar(box, ' + m[1] + ', get_persistent_class(PersistentClassId{0}, ' + m[2] + '), value);', text)
assert count == 3, count
pattern = r'return php::concat\(\{(first, get_str\(\d+\), second, get_str\(\d+\), third)\}\);'
text, count = re.subn(pattern, lambda m: 'return php::concatStrings({' + ', '.join('&(' + x + ')' for x in m[1].split(', ')) + '});', text)
assert count == 1, count
header = pathlib.Path(__file__).resolve().with_name('prototypes.h')
candidate_source = output / 'prototype.cc'
candidate_source.write_text('#include "' + str(header) + '"\n' + text)
compile_command[compile_command.index('-c') + 1] = str(candidate_source)
compile_command[compile_command.index('-o') + 1] = str(output / 'prototype.o')
response = pathlib.Path(link_command[1][1:]).read_text()
assert response.count(original_object) == 1
candidate_response = output / 'prototype.rsp'
candidate_response.write_text(response.replace(original_object, str(output / 'prototype.o')))
link_command[1] = '@' + str(candidate_response)
link_command[link_command.index('-o') + 1] = str(output / 'prototype')
(output / 'commands.txt').write_text(shlex.join(compile_command) + '\n' + shlex.join(link_command) + '\n')
if '--prepare-only' in sys.argv[3:]:
    print('Prepared prototype commands:', output / 'commands.txt')
else:
    subprocess.run(compile_command, check=True)
    subprocess.run(link_command, check=True)
    print('Built prototype:', output / 'prototype')
