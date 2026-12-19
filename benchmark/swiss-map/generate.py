import re
from pathlib import Path

root = Path(__file__).resolve().parent
out = root / 'artifacts'
out.mkdir(exist_ok=True)
body = (root / 'workload.php.in').read_text()
for engine in ('array', 'map', 'reserved'):
    source = (root / 'driver.php').read_text()
    for key in ('int', 'string'):
        init = f'std::map<{key}, int>' if engine != 'array' else ''
        source += '\n' + (body.replace('@TYPE@', key).replace('@KIND@', key.capitalize())
                         .replace('@EMPTY@', init + '()' if init else '[]')
                         .replace('@IMPORT@', init + '($source)' if init else 'array_replace([], $source)'))
    reserve = engine == 'reserved'
    source = source.replace('@RESERVE_MAP@', '\n    $map->reserve(count($keys));' if reserve else '')
    source = source.replace('@RESERVE_COUNTS@', '\n    $counts->reserve(count($queries));' if reserve else '')
    (out / f'{engine}.php').write_text(source)
(out / 'zend.php').write_text("<?php\nrequire __DIR__ . '/array.php';\nmain($argc, $argv);\n")

# Zend runs the same loops with ordinary PHP arrays and PHP objects.
for name in ('records', 'index'):
    source = (root / f'{name}.php').read_text()
    source = re.sub(r'std::map<\w+, \w+>\(\)', '[]', source)
    source = re.sub(r'(?m)^ +\$map->reserve\(count\(\$\w+\)\);\n', '', source)
    source = source.replace('#[Native]\n', '')
    (out / f'{name}-zend.php').write_text(source + '\nmain($argc, $argv);\n')
