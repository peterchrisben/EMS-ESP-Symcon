#!/usr/bin/env python3
"""Checks the locale.json of every module: each English text has a German translation (and nothing else).

Texts are collected from:
- <module>/module.php: ->Translate('…') and BoolDisplay('…', '…')
- modules that use the trait EMSESPValues: libs/EMSESPValues.php and the texts of libs/EMSESPCatalog.php
  (basic selection, system sensors, bus states, switch-time words)
- modules that use EMSESPStats::RESULTS: the names of the evaluation results
- modules that use the traits EMSESPPush / EMSESPCentral / EMSESPTile / EMSESPLogin / EMSESPWarnings: their texts; constants PUSH_MESSAGES and CENTRAL
- <module>/form.json: caption / confirm / label
Call: python3 tests/check_locale.py
"""
import json
import re
import sys
from pathlib import Path

root = Path(__file__).resolve().parent.parent
catalog = (root / "libs" / "EMSESPCatalog.php").read_text(encoding="utf-8")
values = (root / "libs" / "EMSESPValues.php").read_text(encoding="utf-8")
stats = (root / "libs" / "EMSESPStats.php").read_text(encoding="utf-8")

STR = r"'((?:[^'\\]|\\.)*)'"


def unescape(s):
    return s.replace("\\'", "'").replace("\\\\", "\\")


def php_texts(php):
    texts = set(unescape(m) for m in re.findall(r"->Translate\(" + STR + r"\)", php))
    for name in re.findall(r"->Translate\(self::([A-Z_]+)\)", php):
        m = re.search(r"const " + name + r"\s*=\s*" + STR + ";", php)
        if m:
            texts.add(unescape(m.group(1)))
    for m in re.finditer(r"BoolDisplay\(" + STR + r",\s*" + STR + r"\)", php):
        texts.update(unescape(x) for x in m.groups())
    return texts


def catalog_texts():
    texts = set()
    block = re.search(r"const BASIC\s*=\s*\[(.*?)\];", catalog, re.S).group(1)
    texts.update(unescape(m) for m in re.findall(r"=>\s*\[" + STR, block))
    for name in ("SYSTEM_SENSORS", "BUS_STATES", "SWITCH_DAYS", "SWITCH_MODES"):
        block = re.search(r"const " + name + r"\s*=\s*\[(.*?)\];", catalog, re.S).group(1)
        texts.update(unescape(m) for m in re.findall(r"=>\s*" + STR, block))
    # BoolDisplay in the trait is called with variables; its words come from the callers and Display()
    texts.update(["on", "off"])
    return texts


def stats_texts():
    """Names of the evaluation results (translated with Translate($name))."""
    block = re.search(r"const RESULTS\s*=\s*\[(.*?)\];", stats, re.S).group(1)
    return set(unescape(m) for m in re.findall(r"=>\s*\[" + STR + r",\s*" + STR, block) for m in [m[1]])


def group_texts():
    """Column "Group" of the list of results (GROUP_NAMES)."""
    block = re.search(r"const GROUP_NAMES\s*=\s*\[(.*?)\];", stats, re.S).group(1)
    return set(unescape(m) for m in re.findall(r"=>\s*" + STR, block))


def boiler_texts():
    """Names of the results that differ for a boiler (BOILER_NAMES)."""
    block = re.search(r"const BOILER_NAMES\s*=\s*\[(.*?)\];", stats, re.S).group(1)
    return set(unescape(m) for m in re.findall(r"=>\s*" + STR, block))


def const_texts(php):
    """Texts in the constants PUSH_MESSAGES (all strings of an entry) and CENTRAL (the name), translated with Translate($var)."""
    texts = set()
    m = re.search(r"const PUSH_MESSAGES\s*=\s*\[(.*?)\n    \];", php, re.S)
    if m:
        for entry in [re.sub(r"'\w+'\s*=>", "", m.group(1))]:  # without the names of the messages
            texts.update(t for t in (unescape(x) for x in re.findall(STR, entry)) if not re.fullmatch(r"\{\w+\}", t))  # a placeholder alone is no text
    m = re.search(r"const CENTRAL\s*=\s*\[(.*?)\n    \];", php, re.S)
    if m:
        texts.update(unescape(x) for x in re.findall(r"=>\s*\[" + STR, m.group(1)))
    return texts


def walk(node, texts):
    if isinstance(node, dict):
        for key in ("caption", "confirm", "label"):
            if isinstance(node.get(key), str) and node[key]:
                texts.add(node[key])
        for value in node.values():
            walk(value, texts)
    elif isinstance(node, list):
        for value in node:
            walk(value, texts)


errors = []
total = 0
for module in sorted(p.parent for p in root.glob("*/module.json")):
    php = (module / "module.php").read_text(encoding="utf-8")
    texts = php_texts(php)
    if "use EMSESPValues" in php:
        texts |= php_texts(values) | catalog_texts()
    if "BOILER_NAMES" in php:  # the area shows results and groups by name
        texts |= stats_texts() | boiler_texts() | group_texts()
    for trait in ("EMSESPPush", "EMSESPCentral", "EMSESPTile", "EMSESPLogin", "EMSESPLinks", "EMSESPWarnings", "EMSESPKNX"):
        if re.search(r"^\s*use " + trait + r";", php, re.M):
            texts |= php_texts((root / "libs" / (trait + ".php")).read_text(encoding="utf-8"))
    texts |= const_texts(php)
    walk(json.loads((module / "form.json").read_text(encoding="utf-8")), texts)
    total += len(texts)

    locale = json.loads((module / "locale.json").read_text(encoding="utf-8"))
    tr = locale.get("translations", {})
    name = module.name
    if set(tr) != {"de"}:
        errors.append(f"{name}: locale.json darf nur 'de' enthalten, hat {sorted(tr)}")
    de = tr.get("de", {})
    for t in sorted(texts):
        if t not in de:
            errors.append(f"{name}: fehlt in de: {t!r}")
        if re.search(r"[äöüÄÖÜß]", t):
            errors.append(f"{name}: Umlaut im englischen Text: {t!r}")
    for t in sorted(set(de) - texts):
        errors.append(f"{name}: überzählig in de: {t!r}")
    for t, g in de.items():
        if sorted(re.findall(r"%[sd%]", t)) != sorted(re.findall(r"%[sd%]", g)):
            errors.append(f"{name}: Platzhalter verschieden: {t!r}")

for e in errors:
    print("FEHLER:", e)
print(f"{total} Texte geprüft, {len(errors)} Fehler")
sys.exit(1 if errors else 0)
