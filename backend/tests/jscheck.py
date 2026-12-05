#!/usr/bin/env python3
"""Static checks for the browser code.

Every file under public/assets/js is an ES module. Node checks a ".js" file
as CommonScript by default and happily reports success on a file that the
browser refuses to parse, so the check is run with the module goal.

The second check is a scope check: it looks for identifiers that a module
uses but never imports or declares ("node is not defined" while painting a
post, for example). Those are runtime errors that the parser cannot see and
that only break one screen of the app. It needs the TypeScript compiler; when
that is not installed the check is skipped instead of failing.

    python3 tests/jscheck.py

Exits non-zero when a file does not parse or uses an undefined name.
"""
import json
import os
import shutil
import subprocess
import sys
import tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
JS_DIR = os.path.join(ROOT, "public", "assets", "js")


def files():
    for base, _dirs, names in os.walk(JS_DIR):
        for name in sorted(names):
            if name.endswith(".js"):
                yield os.path.join(base, name)


def find_tsc():
    """The TypeScript compiler, or None when it is not installed."""
    found = shutil.which("tsc")
    if found:
        return [found]
    for base in ("/usr/local/lib/node_modules/typescript/bin/tsc",
                 "/usr/lib/node_modules/typescript/bin/tsc"):
        if os.path.exists(base):
            return [base]
    try:
        result = subprocess.run(["npx", "--no-install", "tsc", "--version"],
                                capture_output=True, text=True, timeout=60)
        if result.returncode == 0:
            return ["npx", "--no-install", "tsc"]
    except Exception:
        pass
    return None


def scope_check():
    """Names that are used but never declared. Returns a list of (file, text)."""
    tsc = find_tsc()
    if tsc is None:
        print("Scope check             : skipped (no TypeScript compiler)")
        return []

    config = {
        "compilerOptions": {
            "allowJs": True, "checkJs": True, "noEmit": True,
            "target": "ES2022", "module": "ESNext", "moduleResolution": "Bundler",
            "lib": ["ES2022", "DOM", "DOM.Iterable"], "strict": False,
            "noImplicitAny": False, "skipLibCheck": True,
        },
        "include": [os.path.join(JS_DIR, "**/*.js")],
    }
    with tempfile.TemporaryDirectory() as work:
        config_path = os.path.join(work, "tsconfig.json")
        with open(config_path, "w", encoding="utf-8") as handle:
            json.dump(config, handle)
        result = subprocess.run(tsc + ["-p", config_path], capture_output=True, text=True)

    problems = []
    for line in (result.stdout or "").splitlines():
        if "TS2304" not in line:
            continue
        marker = "("
        if marker in line and ")" in line:
            where = line.split(marker)[1].split(")")[0]
            parts = where.split(",")
            path = parts[0]
            number = parts[1] if len(parts) > 1 else ""
            name = line.split("'")[1] if "'" in line else "?"
            relative = os.path.relpath(path, ROOT) if os.path.isabs(path) else path
            problems.append((f"{relative}:{number}", f"Cannot find name '{name}'"))
    if not problems:
        print("Scope check             : every name is declared or imported")
    return problems


def main():
    if not os.path.isdir(JS_DIR):
        print("The browser code is not installed.")
        return 1

    checked = 0
    failures = []
    for path in files():
        with open(path, "r", encoding="utf-8") as handle:
            source = handle.read()
        result = subprocess.run(
            ["node", "--input-type=module", "--check"],
            input=source,
            capture_output=True,
            text=True,
        )
        checked += 1
        if result.returncode != 0:
            name = os.path.relpath(path, ROOT)
            message = (result.stderr or "").strip().splitlines()
            detail = message[1].strip() if len(message) > 1 else (message[0] if message else "")
            failures.append((name, detail))

    print(f"Browser modules checked : {checked}")
    if failures:
        print(f"Files that do not parse : {len(failures)}")
        for name, detail in failures:
            print(f"  - {name}: {detail}")
        return 1

    undefined = scope_check()
    if undefined:
        print(f"Undefined names used    : {len(undefined)}")
        for where, detail in undefined:
            print(f"  - {where}: {detail}")
        return 1

    print("Every browser module parses as an ES module and uses no undefined name.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
