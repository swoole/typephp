#!/usr/bin/env python3
"""Build audit-only C++ substitutions, retaining the baseline's other objects.

Usage: build-prototype.py <baseline-build.log> <output-directory> [--prepare-only]
Compile only inside the authorized, resource-limited serial build environment.
--prepare-only writes sources and commands without compiling or linking.
The baseline must be built from this directory's benchmark.php with -O2.
"""
import pathlib
import shlex
import subprocess
import sys

log = pathlib.Path(sys.argv[1]).read_text().splitlines()
output = pathlib.Path(sys.argv[2]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log
                       if line.startswith("g++ -c ") and "/benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log
                    if line.startswith("g++ '@") and " -o " in line)
source = pathlib.Path(compile_command[compile_command.index("-c") + 1])
original_object = compile_command[compile_command.index("-o") + 1]
text = source.read_text()
replacements = {
    "php::same(value, 7L)": "typephp_audit::sameInteger(value, 7L)",
    "php::same(value, get_str(0))": "typephp_audit::sameString(value, get_str(0))",
    "php::same(word, get_str(0))": "typephp_audit::sameString(word, get_str(0))",
    "php::same(word, php::empty_string)": "typephp_audit::sameString(word, php::empty_string)",
    "php::concat({left, get_str(4), right})":
        "typephp_audit::concatStrings<3>({&left, &get_str(4), &right})",
}
for before, after in replacements.items():
    assert text.count(before) == 1, before
    text = text.replace(before, after)
start = text.index("php::Array php_packeddynamic(")
end = text.index("\n}", start)
body = text[start:end]
assert body.count("php::Array{") == 1 and body.count("    });") == 1
body = body.replace("php::Array{", "typephp_audit::packed({").replace("    });", "    }));")
text = text[:start] + body + text[end:]
header = pathlib.Path(__file__).resolve().with_name("prototypes.h")
candidate_source = output / "prototype.cc"
candidate_source.write_text('#include "' + str(header) + '"\n' + text)
compile_command[compile_command.index("-c") + 1] = str(candidate_source)
compile_command[compile_command.index("-o") + 1] = str(output / "prototype.o")
response = pathlib.Path(link_command[1][1:]).read_text()
assert response.count(original_object) == 1
candidate_response = output / "prototype.rsp"
candidate_response.write_text(response.replace(original_object, str(output / "prototype.o")))
link_command[1] = "@" + str(candidate_response)
link_command[link_command.index("-o") + 1] = str(output / "prototype")
(output / "commands.txt").write_text(shlex.join(compile_command) + "\n" + shlex.join(link_command) + "\n")
if "--prepare-only" in sys.argv[3:]:
    print("Prepared audit prototype commands:", output / "commands.txt")
else:
    subprocess.run(compile_command, check=True)
    subprocess.run(link_command, check=True)
    print("Built audit prototype:", output / "prototype")
