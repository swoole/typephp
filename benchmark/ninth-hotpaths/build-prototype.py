#!/usr/bin/env python3
"""Audit substitutions only; run native commands inside the serial container.

Usage: build-prototype.py BUILD.log OUTPUT dispatch|storage|fused
The baseline source must be this directory's benchmark.php.
"""
import pathlib
import re
import shlex
import subprocess
import sys

log = pathlib.Path(sys.argv[1]).read_text().splitlines()
output = pathlib.Path(sys.argv[2]).resolve()
mode = sys.argv[3]
assert mode in ("dispatch", "storage", "fused")
output.mkdir(parents=True, exist_ok=True)
compile_command = next(shlex.split(line) for line in log
                       if line.startswith("g++ -c ") and "/benchmark.cc'" in line)
link_command = next(shlex.split(line) for line in log
                    if line.startswith("g++ '@") and " -o " in line)
source = pathlib.Path(compile_command[compile_command.index("-c") + 1])
old_object = compile_command[compile_command.index("-o") + 1]
text = source.read_text()
changes = []
for name, expected_count in [("ninthbyte", 1), ("ninthword", 2)]:
    pattern = r"php::Int php_" + name + r"\([^\n]*\) \{.*?\n\}"
    match = re.search(pattern, text, re.S)
    assert match, name
    before = match.group()
    body = before
    fetches = re.findall(r"\b(\w+) = bytes\.offsetGet\(([^\n]*)\);", body)
    captures = [capture for capture, _ in fetches]
    assert len(captures) == expected_count, (name, captures)
    for capture, index in fetches:
        call = (r"php::call\(get_persistent_func\(PersistentFuncId\{\d+\}, get_str\(\d+\)\), "
                r"php::VarList\{php::deindirect\(" + re.escape(capture) + r"\)\}\)")
        argument = "php::toString(" + capture + ")" if mode == "dispatch" else capture
        replacement = "php::fn::ord(" + argument + ")"
        if mode == "fused":
            replacement = capture
        body, count = re.subn(call, replacement, body)
        assert count == 1, (name, capture, count)
        if mode == "storage":
            declaration = "php::Var " + capture + ";"
            assert body.count(declaration) == 1, declaration
            body = body.replace(declaration, "php::Str " + capture + ";")
        elif mode == "fused":
            # Keep the read at its original statement, before any following
            # effects. Only its result representation changes to a native byte.
            declaration = "php::Var " + capture + ";"
            fetch = capture + " = bytes.offsetGet(" + index + ");"
            cleanup = capture + ".unset();"
            for statement in (declaration, fetch, cleanup):
                assert body.count(statement) == 1, statement
            body = body.replace(declaration, "php::Int " + capture + " = 0;")
            body = body.replace(fetch, capture + " = typephp_audit::byteAt(bytes, " + index + ");")
            body = body.replace("    " + cleanup + "\n", "")
    changes.append(before + "\n\n// AUDIT " + mode + "\n" + body)
    text = text[:match.start()] + body + text[match.end():]
(output / "generated-changes.txt").write_text("\n\n".join(changes) + "\n")
candidate = output / "prototype.cc"
header = pathlib.Path(__file__).resolve().with_name("prototypes.h")
candidate.write_text(('#include "' + str(header) + '"\n' if mode == "fused" else '') + text)
compile_command[compile_command.index("-c") + 1] = str(candidate)
compile_command[compile_command.index("-o") + 1] = str(output / "prototype.o")
response = pathlib.Path(link_command[1][1:]).read_text()
assert response.count(old_object) == 1
candidate_response = output / "prototype.rsp"
candidate_response.write_text(response.replace(old_object, str(output / "prototype.o")))
link_command[1] = "@" + str(candidate_response)
link_command[link_command.index("-o") + 1] = str(output / "ninth-hotpaths")
if mode == "fused":
    # Separate Release DSO prevents the benchmark TU from inlining the helper
    # and retains a realistic exported SDK call boundary.
    library = output / "libninth-probe.so"
    includes = [word for word in compile_command if word.startswith("-I")]
    helper = ["g++", "-O3", "-DNDEBUG", "-fPIC", "-shared", "-std=c++17", *includes,
              str(header.with_suffix(".cc")), "-o", str(library)]
    subprocess.run(helper, check=True)
    link_command += ["-L" + str(output), "-lninth-probe", "-Wl,-rpath," + str(output)]
(output / "commands.txt").write_text(shlex.join(compile_command) + "\n" + shlex.join(link_command) + "\n")
subprocess.run(compile_command, check=True)
subprocess.run(link_command, check=True)
print("Built audit-only", mode, "prototype:", output / "ninth-hotpaths")
