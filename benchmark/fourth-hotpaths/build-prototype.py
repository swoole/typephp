#!/usr/bin/env python3
"""Prepare/build benchmark-only substitutions. Native work requires the capped container."""
import pathlib
import shlex
import subprocess
import sys

log = pathlib.Path(sys.argv[1]).read_text().splitlines()
output = pathlib.Path(sys.argv[2]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log
                       if line.startswith('g++ -c ') and "/benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log
                    if line.startswith("g++ '@") and ' -o ' in line)
source = pathlib.Path(compile_command[compile_command.index('-c') + 1])
original_object = compile_command[compile_command.index('-o') + 1]
text = source.read_text()
replacements = {
    'php::exists(values, {{php::ArrayDimFetch, php::Var(get_str(0))}}, tmp_var_1)':
        'typephp_fourth_audit::present(values, get_str(0), tmp_var_1)',
    'php::exists(values, {{php::ArrayDimFetch, php::Var(0L)}}, tmp_var_1)':
        'typephp_fourth_audit::present(values, 0L, tmp_var_1)',
    'php::exists(values, {{php::ArrayDimFetch, php::Var(get_str(0))}})':
        'typephp_fourth_audit::present(values, get_str(0))',
    'values.appendValue(value)': 'typephp_fourth_audit::appendInteger(values, value)',
    'values.item(get_str(0), true) = i': 'typephp_fourth_audit::storeInteger(values, get_str(0), i)',
    'values.item(0L, true) = i': 'typephp_fourth_audit::storeInteger(values, 0L, i)',
}
for before, after in replacements.items():
    assert text.count(before) == 1, before
    text = text.replace(before, after)
for name in ['coalescestring', 'coalesceinteger']:
    start = text.index('php::Int php_' + name + '(')
    end = text.index('\n}', start)
    body = text[start:end]
    assert body.count('    php::Var tmp_var_1;\n') == 1
    body = body.replace('    php::Var tmp_var_1;\n', '')
    body = body.replace('if (typephp_fourth_audit::present(', 'if (!typephp_fourth_audit::present(')
    before = ', tmp_var_1)) {\n        tmp_var_0 = tmp_var_1;\n    } else {'
    assert body.count(before) == 1
    body = body.replace(before, ', tmp_var_0)) {')
    text = text[:start] + body + text[end:]
for name in ['associativethree', 'associativeeight']:
    start = text.index('php::Array php_' + name + '(')
    end = text.index('\n}', start)
    body = text[start:end]
    assert body.count('php::Array{') == 1 and body.count('    });') == 1
    body = body.replace('php::Array{', 'typephp_fourth_audit::uniqueMap({').replace('    });', '    }));')
    text = text[:start] + body + text[end:]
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
