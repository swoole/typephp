#!/usr/bin/env python3
"""Audit only: replace two functions in this directory's generated fixture.

Usage: build-chr-prototype.py BASELINE_BUILD.log OUTPUT
Compile serially inside the same capped container as the baseline.
"""
import pathlib
import re
import shlex
import subprocess
import sys

log = pathlib.Path(sys.argv[1]).read_text().splitlines()
output = pathlib.Path(sys.argv[2]).resolve()
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log
                       if line.startswith("g++ -c ") and "/chr-benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log
                    if line.startswith("g++ '@") and " -o " in line)
source = pathlib.Path(compile_command[compile_command.index("-c") + 1])
old_object = compile_command[compile_command.index("-o") + 1]
text = source.read_text()
changes = []
for name in ("protocolchrmixed", "protocolxor"):
    match = re.search(r"php::Str php_" + name + r"\([^\n]*\) \{.*?\n\}", text, re.S)
    assert match, name
    before = match.group()
    body = before
    if name == "protocolchrmixed":
        pattern = (r"php::toString\(php::call\((get_persistent_func\(PersistentFuncId\{\d+\}, "
                   r"get_str\(\d+\)\)), php::VarList\{value\}\)\)")
        body, count = re.subn(pattern, r"typephp_audit::chrChecked(value, \1)", body)
        assert count == 1
    else:
        fetches = re.findall(r"\b(\w+) = payload\.offsetGet\(([^\n]*)\);", body)
        assert len(fetches) == 1
        capture, index = fetches[0]
        body = body.replace("php::Var " + capture + ";", "php::Int " + capture + " = 0;")
        body = body.replace(capture + " = payload.offsetGet(" + index + ");",
                            capture + " = typephp_audit::byteAt(payload, " + index + ");")
        body, count = re.subn(r"(?m)^\s*" + re.escape(capture) + r"\.unset\(\);\n", "", body)
        assert count == 1
        pattern = (r"php::call\(get_persistent_func\(PersistentFuncId\{\d+\}, get_str\(\d+\)\), "
                   r"php::VarList\{php::deindirect\(" + re.escape(capture) + r"\)\}\)")
        body, count = re.subn(pattern, capture, body)
        assert count == 1
    changes.append(before + "\n\n// AUDIT ONLY\n" + body)
    text = text[:match.start()] + body + text[match.end():]
directory = pathlib.Path(__file__).resolve().parent
candidate = output / "prototype.cc"
candidate.write_text('#include "' + str(directory / "chr-prototypes.h") + '"\n' + text)
(output / "generated-changes.txt").write_text("\n\n".join(changes))
compile_command[compile_command.index("-c") + 1] = str(candidate)
compile_command[compile_command.index("-o") + 1] = str(output / "prototype.o")
response = pathlib.Path(link_command[1][1:]).read_text()
assert response.count(old_object) == 1
candidate_response = output / "prototype.rsp"
candidate_response.write_text(response.replace(old_object, str(output / "prototype.o")))
link_command[1] = "@" + str(candidate_response)
link_command[link_command.index("-o") + 1] = str(output / "chr-protocol")
includes = [word for word in compile_command if word.startswith("-I")]
helper = ["g++", "-O3", "-DNDEBUG", "-fPIC", "-shared", "-std=c++17", *includes,
          str(directory / "prototypes.cc"), str(directory / "chr-prototypes.cc"),
          "-o", str(output / "libchr-probe.so")]
link_command += ["-L" + str(output), "-lchr-probe", "-Wl,-rpath," + str(output)]
(output / "commands.txt").write_text("\n".join(shlex.join(command) for command in
                                              (helper, compile_command, link_command)) + "\n")
for command in (helper, compile_command, link_command):
    subprocess.run(command, check=True)
