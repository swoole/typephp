#!/usr/bin/env python3
"""Build isolated SDK factory variants serially inside the capped container."""
from pathlib import Path
import os
import re
import shlex
import subprocess
import sys

work = Path(sys.argv[1]).resolve()
sdk = Path(os.environ['PHPX_HOME'])
php = Path(os.environ['PHP_HOME'])
source = (sdk / 'src/std/array.cc').read_text()
before = re.search(r'^Array array_fill\(.*?^\}', source, re.M | re.S).group(0)
after = before.replace('return Array();', 'return Array::emptyValue();')
old_result = '    Array result;\n    zval_ptr_dtor(result.ptr());\n    ZVAL_ARR(result.ptr(), dest);\n    return result;'
assert old_result in after
after = after.replace(old_result, '    return Array::adoptArray(dest);')
old_loop = '''        ZEND_HASH_FILL_PACKED(dest) {
            for (Int i = 0; i < count; i++) {
                ZVAL_COPY(&val_copy, value.unwrap_ptr());
                ZEND_HASH_FILL_ADD(&val_copy);
            }
        }
        ZEND_HASH_FILL_END();'''
new_loop = '''        zval seed;
        ZVAL_COPY_VALUE(&seed, value.unwrap_ptr());
        if (Z_REFCOUNTED(seed)) { GC_ADDREF_EX(Z_COUNTED(seed), static_cast<uint32_t>(count)); }
        ZEND_HASH_FILL_PACKED(dest) {
            for (Int i = 0; i < count; i++) { ZEND_HASH_FILL_ADD(&seed); }
        }
        ZEND_HASH_FILL_END();'''
assert old_loop in after
bulk = after.replace(old_loop, new_loop)
includes = shlex.split(subprocess.check_output([str(php / 'bin/php-config'), '--includes'], text=True))
commands = []
for name, function in [('before', before), ('after', after), ('bulk', bulk)]:
    cpp = work / ('fill-' + name + '.cc')
    cpp.write_text('#include "std/array.h"\n#include <climits>\nnamespace php::fn {\n' + function + '\n}\n')
    obj = work / ('fill-' + name + '.o')
    library = work / ('fill-' + name + '.so')
    compile_command = ['g++', '-c', '-O3', '-DNDEBUG', '-fPIC', '-Wall', '-std=c++17',
                       '-I' + str(work / 'prototype/sdk-include'), '-I' + str(sdk / 'include'),
                       *includes, str(cpp), '-o', str(obj)]
    link_command = ['g++', '-shared', str(obj), '-L' + str(sdk / 'lib'), '-L' + str(php / 'lib'),
                    '-lphpx', '-lphp', '-o', str(library)]
    with (work / ('fill-' + name + '-build.log')).open('w') as log:
        for command in (compile_command, link_command):
            commands.append(shlex.join(command))
            subprocess.run(command, check=True, stdout=log, stderr=subprocess.STDOUT)
(work / 'factory-commands.txt').write_text('\n'.join(commands) + '\n')
print('Built before/allocation-only/bulk factories with identical -O3 PIC flags')
