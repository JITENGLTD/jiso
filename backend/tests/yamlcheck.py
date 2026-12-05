#!/usr/bin/env python3
"""Minimal YAML validator for the generated OpenAPI file.

The sandbox has no YAML library and no network access, so this parses the
subset of YAML that scripts/generate_openapi.php emits:

  * block mappings and block sequences (two space indentation)
  * plain, single quoted and double quoted scalars
  * folded flow collections on a single line ([a, b] and {a: b})
  * comments and blank lines

It is not a general YAML parser - it exists to prove that the generated
document is well formed, that the structure is what an OpenAPI reader
expects, and that the path/operation counts are stable.

    python3 tests/yamlcheck.py docs/openapi.yaml
"""
import json
import re
import sys


class YamlError(Exception):
    pass


KEY_RE = re.compile(r"^(?P<indent> *)(?P<key>\"[^\"]*\"|'[^']*'|[^:#]+?)(?P<sep>:(?=\s|$))")


def _strip_comment(line, quote=None):
    """Removes a trailing comment and reports the quote state at the end.

    The quote state is passed in and returned so a quoted scalar may span
    several lines. A quote character only opens a quoted scalar when it
    starts a value - inside a plain scalar an apostrophe is just a character
    ("the caller's own account").
    """
    out = []
    i = 0
    at_value_start = False
    while i < len(line):
        ch = line[i]
        if quote:
            if ch == "\\" and quote == '"':
                out.append(ch)
                i += 1
                if i < len(line):
                    out.append(line[i])
                    i += 1
                continue
            if ch == quote:
                quote = None
            out.append(ch)
        else:
            if at_value_start and ch in "\"'":
                quote = ch
                at_value_start = False
                out.append(ch)
            elif ch == "#" and (not out or out[-1] in " \t"):
                break
            else:
                if ch == ":" and (i + 1 >= len(line) or line[i + 1] in " \t"):
                    at_value_start = True
                elif ch in "-[{" and (i == 0 or line[i - 1] in " \t"):
                    at_value_start = True
                elif ch == "," and (i == 0 or line[i - 1] in " \t"):
                    at_value_start = True
                elif ch not in " \t":
                    at_value_start = False
                out.append(ch)
        i += 1
    return "".join(out).rstrip(), quote


def _logical_lines(raw_lines):
    """Joins the physical lines of a multi-line quoted scalar."""
    out = []
    pending = None
    quote = None
    for raw in raw_lines:
        text, quote = _strip_comment(raw, quote)
        if pending is not None:
            pending += "\n" + text
            if quote is None:
                out.append(pending)
                pending = None
            continue
        if quote is not None:
            pending = text
            continue
        out.append(text)
    if pending is not None:
        raise YamlError("unterminated quoted scalar at the end of the file")
    return out


def _scalar(text):
    text = text.strip()
    if text == "" or text == "~" or text.lower() == "null":
        return None
    if text.lower() in ("true", "false"):
        return text.lower() == "true"
    if text.lower() in ("yes", "no"):
        raise YamlError("ambiguous boolean: " + text)
    if len(text) >= 2 and text[0] == text[-1] == '"':
        # A quoted scalar may span lines; YAML folds the line breaks to spaces.
        folded = re.sub(r"\s*\n\s*", " ", text)
        try:
            return json.loads(folded)
        except ValueError as exc:
            raise YamlError("bad double quoted scalar: " + text[:60]) from exc
    if len(text) >= 2 and text[0] == text[-1] == "'":
        return text[1:-1].replace("''", "'")
    if text.startswith("["):
        return _flow_sequence(text)
    if text.startswith("{"):
        return _flow_mapping(text)
    if text.startswith("|") or text.startswith(">"):
        raise YamlError("block scalars are not supported by this checker")
    try:
        return int(text)
    except ValueError:
        pass
    try:
        return float(text)
    except ValueError:
        pass
    return text


def _split_flow(body):
    parts = []
    depth = 0
    quote = None
    current = ""
    for ch in body:
        if quote:
            current += ch
            if ch == quote:
                quote = None
            continue
        if ch in "\"'":
            quote = ch
            current += ch
            continue
        if ch in "[{":
            depth += 1
        elif ch in "]}":
            depth -= 1
        if ch == "," and depth == 0:
            parts.append(current)
            current = ""
            continue
        current += ch
    if current.strip() != "":
        parts.append(current)
    return [p.strip() for p in parts]


def _flow_sequence(text):
    if not text.endswith("]"):
        raise YamlError("unterminated flow sequence: " + text[:60])
    return [_scalar(p) for p in _split_flow(text[1:-1])]


def _flow_mapping(text):
    if not text.endswith("}"):
        raise YamlError("unterminated flow mapping: " + text[:60])
    result = {}
    for part in _split_flow(text[1:-1]):
        if ":" not in part:
            raise YamlError("bad flow mapping entry: " + part[:60])
        key, _, value = part.partition(":")
        result[_scalar(key)] = _scalar(value)
    return result


class Parser:
    def __init__(self, lines):
        self.lines = lines
        self.pos = 0

    def peek(self):
        while self.pos < len(self.lines):
            stripped = self.lines[self.pos]
            if stripped.strip() == "":
                self.pos += 1
                continue
            if "\t" in stripped[: len(stripped) - len(stripped.lstrip())]:
                raise YamlError("tab used for indentation on line %d" % (self.pos + 1))
            return stripped
        return None

    def parse(self, indent):
        line = self.peek()
        if line is None:
            return None
        current = len(line) - len(line.lstrip())
        if current < indent:
            return None
        if line.lstrip().startswith("- "):
            return self.parse_sequence(current)
        return self.parse_mapping(current)

    def parse_sequence(self, indent):
        items = []
        while True:
            line = self.peek()
            if line is None:
                break
            current = len(line) - len(line.lstrip())
            if current != indent or not line.lstrip().startswith("- "):
                break
            rest = line.lstrip()[2:].strip()
            self.pos += 1
            if rest == "":
                items.append(self.parse(indent + 2))
                continue
            match = KEY_RE.match(rest)
            if match and match.group("sep").strip() == ":":
                # "- key: value" starts a mapping that continues on the next lines
                key = _scalar(match.group("key"))
                value_text = rest[match.end():].strip()
                mapping = {}
                if value_text == "":
                    nested = self.parse(indent + 4)
                    mapping[key] = nested
                else:
                    mapping[key] = _scalar(value_text)
                while True:
                    nxt = self.peek()
                    if nxt is None:
                        break
                    nxt_indent = len(nxt) - len(nxt.lstrip())
                    if nxt_indent <= indent or nxt.lstrip().startswith("- "):
                        break
                    sub = self.parse_mapping(nxt_indent)
                    if not isinstance(sub, dict):
                        break
                    mapping.update(sub)
                items.append(mapping)
                continue
            items.append(_scalar(rest))
        return items

    def parse_mapping(self, indent):
        result = {}
        while True:
            line = self.peek()
            if line is None:
                break
            current = len(line) - len(line.lstrip())
            if current != indent:
                if current < indent:
                    break
                raise YamlError("unexpected indentation on line %d: %s" % (self.pos + 1, line.strip()[:60]))
            match = KEY_RE.match(line.lstrip())
            if not match:
                raise YamlError("not a mapping entry on line %d: %s" % (self.pos + 1, line.strip()[:60]))
            key = _scalar(match.group("key"))
            value_text = line.lstrip()[match.end():].strip()
            self.pos += 1
            if value_text == "":
                nxt = self.peek()
                if nxt is None:
                    result[key] = None
                    continue
                nxt_indent = len(nxt) - len(nxt.lstrip())
                if nxt_indent > indent:
                    result[key] = self.parse(nxt_indent)
                elif nxt.lstrip().startswith("- ") and nxt_indent == indent:
                    result[key] = self.parse_sequence(indent)
                else:
                    result[key] = None
                continue
            result[key] = _scalar(value_text)
        return result


def unsafe_plain_scalars(lines):
    """Finds values written as plain scalars that YAML would misread.

    A plain scalar may not contain ": " (that starts a mapping) or " #"
    (that starts a comment); such a value has to be quoted.
    """
    problems = []
    for number, line in enumerate(lines, 1):
        stripped = line.strip()
        if not stripped or stripped.startswith("#") or stripped.startswith("- "):
            continue
        match = KEY_RE.match(stripped)
        if not match:
            continue
        value = stripped[match.end():].strip()
        if not value or value[0] in "\"'[{":
            continue
        if ": " in value or value.endswith(":") or " #" in value:
            problems.append((number, stripped[:90]))
    return problems


def load(path):
    with open(path, "r", encoding="utf-8") as handle:
        raw = handle.read()
    lines = _logical_lines(raw.split("\n"))
    parser = Parser(lines)
    return parser.parse(0), lines


def main():
    path = sys.argv[1] if len(sys.argv) > 1 else "docs/openapi.yaml"
    try:
        document, lines = load(path)
    except YamlError as exc:
        print("FAIL  %s is not well formed: %s" % (path, exc))
        return 1
    if not isinstance(document, dict):
        print("FAIL  %s did not parse into a mapping" % path)
        return 1
    paths = document.get("paths") or {}
    methods = ("get", "post", "put", "patch", "delete")
    operations = sum(1 for item in paths.values() for key in item if key in methods)
    problems = []
    if document.get("openapi") != "3.0.3":
        problems.append("unexpected openapi version %r" % document.get("openapi"))
    if not document.get("info", {}).get("title"):
        problems.append("info.title is missing")
    for route, item in paths.items():
        if not route.startswith("/"):
            problems.append("path %r does not start with a slash" % route)
        for key, operation in item.items():
            if key not in methods:
                continue
            if not isinstance(operation, dict):
                problems.append("%s %s is not a mapping" % (key.upper(), route))
                continue
            if "responses" not in operation:
                problems.append("%s %s has no responses" % (key.upper(), route))
    for number, text in unsafe_plain_scalars(lines):
        problems.append("line %d is an unquoted plain scalar that YAML misreads: %s" % (number, text))
    if problems:
        print("FAIL  %s parsed but the OpenAPI structure is wrong:" % path)
        for problem in problems[:20]:
            print("      - " + problem)
        return 1
    print("PASS  %s parses: openapi %s, %d paths, %d operations"
          % (path, document.get("openapi"), len(paths), operations))
    return 0


if __name__ == "__main__":
    sys.exit(main())
