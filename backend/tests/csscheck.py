#!/usr/bin/env python3
"""Checks that every CSS class the browser code uses actually exists.

A class that is only in the JavaScript renders as an unstyled element, which
is how a screen quietly stops looking like the wireframe.

    python3 tests/csscheck.py
"""
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CSS_DIR = os.path.join(ROOT, 'public', 'assets', 'css')
JS = os.path.join(ROOT, 'public', 'assets', 'js')


def css_classes(path):
    text = open(path, encoding='utf-8').read()
    # A class selector is ".name" that is not inside a comment.
    text = re.sub(r'/\*.*?\*/', '', text, flags=re.S)
    return set(re.findall(r'\.(-?[A-Za-z_][\w-]*)', text))


def all_css_classes():
    """Every class rule in every stylesheet of the app."""
    known = set()
    for name in sorted(os.listdir(CSS_DIR)):
        if not name.endswith('.css'):
            continue
        known |= css_classes(os.path.join(CSS_DIR, name))
    return known


def js_classes(path):
    text = open(path, encoding='utf-8').read()
    found = set()
    # className: 'a b'  and  class="a b"
    for match in re.finditer(r'className\s*:\s*[`\'"]([^`\'"]+)[`\'"]', text):
        found.update(re.findall(r'[A-Za-z_][\w-]*', match.group(1)))
    for match in re.finditer(r'class\s*=\s*[`\'"]([^`\'"]+)[`\'"]', text):
        found.update(re.findall(r'[A-Za-z_][\w-]*', match.group(1)))
    # className built with a + operator: 'a ' + (x ? 'b' : 'c')
    for match in re.finditer(r'className\s*=\s*[^;]*?;', text):
        for literal in re.findall(r'[`\'"]([^`\'"]*)[`\'"]', match.group(0)):
            found.update(re.findall(r'[A-Za-z_][\w-]*', literal))
    return found


def main():
    known = all_css_classes()
    used = {}
    for dirpath, _dirnames, filenames in os.walk(JS):
        for name in sorted(filenames):
            if not name.endswith('.js'):
                continue
            path = os.path.join(dirpath, name)
            relative = os.path.relpath(path, ROOT)
            for name in sorted(js_classes(path)):
                used.setdefault(name, set()).add(relative)

    missing = {}
    for name, files in used.items():
        if name in known:
            continue
        # Ignore the utility words that are not classes.
        if name in ('class', 'name', 'type', 'style', 'text', 'true', 'false', 'null'):
            continue
        # A class that is only a prefix, built at runtime ("badge--" + colour).
        if name.endswith('--'):
            continue
        missing[name] = files

    print("Classes in the stylesheet : %d" % len(known))
    print("Classes used by the code   : %d" % len(used))
    print("Classes without a rule     : %d\n" % len(missing))

    if missing:
        print("These classes are used in the code but have no rule in app.css:\n")
        for name in sorted(missing):
            files = ', '.join(sorted(missing[name]))
            print("  .%-34s %s" % (name, files))
        print("\n")
        return 1

    print("Every class the code uses has a rule in the stylesheet.\n")
    return 0


if __name__ == '__main__':
    sys.exit(main())
