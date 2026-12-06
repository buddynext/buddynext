#!/usr/bin/env python3
"""Glossary gate: one word per core product term per locale, in Free and Pro.

For every shipped languages/<domain>-<locale>.po, an entry whose msgid contains a glossary term
(Space, Community, Plan, Member, Feed, Post, Connection, Follower, Moderator, Badge) must not carry a
forbidden variant of that term in its msgstr. A member who reads "Spaces", then "Bereiche", then "Raeume"
for the same thing sees three different features. The chosen word per term per locale and the
forbidden variants live in .wbcom-i18n-variants.json (Free repo root, shared by Pro); the table is
published in free-internal/docs/standards/TRANSLATION-READINESS.md.

Release gate: bin/check.sh skips it under --staged. Pro runs this same file from ../buddynext.

Usage: check-i18n-glossary.py [plugin-dir] [--counts]
  --counts  print the per-locale count of entries using a forbidden variant, then exit 0.
Fix: rewrite the msgstr with the chosen word (declined / inflected as the language needs), keep
every placeholder, then bin/i18n.sh.
"""
import collections
import glob
import importlib.util
import json
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location("bn_check_translations", os.path.join(HERE, "check-translations.py"))
ct = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ct)


def scan(po, locale, cfg):
    strips = [re.compile(x) for x in cfg.get("strip", [])]
    found = collections.defaultdict(list)
    for e in ct.parse(po):
        if not e["id"] or "fuzzy" in e["flags"]:
            continue
        src = e["id"] + " " + (e["plural"] or "")
        text = " ".join(e["str"].values())
        for rx in strips:
            text = rx.sub(" ", text)
        for term, t in cfg["terms"].items():
            forbid = t["locales"].get(locale, {}).get("forbid", [])
            if not forbid or not re.search(t["match"], src, re.I):
                continue
            if t.get("exclude") and re.search(t["exclude"], src, re.I):
                continue
            for pat in forbid:
                m = re.search(pat, text)
                if m:
                    found[term].append((e["line"], e["id"], m.group(0)))
                    break
    return found


def main():
    args = [a for a in sys.argv[1:] if not a.startswith("--")]
    counts_only = "--counts" in sys.argv
    root = os.path.abspath(args[0] if args else os.path.join(HERE, ".."))
    domain = os.path.basename(root)
    cfg_path = os.path.join(HERE, "..", ".wbcom-i18n-variants.json")
    with open(cfg_path, encoding="utf-8") as fh:
        cfg = json.load(fh)
    files = sorted(glob.glob(os.path.join(root, "languages", domain + "-*.po")))
    if not files:
        print("FAIL: no %s-*.po in %s/languages" % (domain, root), file=sys.stderr)
        return 1
    terms = list(cfg["terms"])
    print("%-8s %6s  %s" % ("locale", "total", "  ".join("%s" % t[:6] for t in terms)))
    failed = False
    notes = []
    for f in files:
        locale = os.path.basename(f)[len(domain) + 1:-3]
        found = scan(f, locale, cfg)
        n = sum(len(v) for v in found.values())
        print("%-8s %6d  %s" % (locale, n, "  ".join("%6d" % len(found.get(t, [])) for t in terms)))
        for t, rows in found.items():
            for line, msgid, hit in rows[:3]:
                notes.append("    %s:%d [%s] used '%s' (chosen: %s): %s" % (os.path.basename(f), line, t, hit, cfg["terms"][t]["locales"][locale]["canon"], msgid[:60].replace("\n", " ")))
        failed = failed or n
    if counts_only:
        return 0
    for line in notes[:60]:
        print(line, file=sys.stderr)
    if failed:
        print("FAIL: a translated string uses a variant of a glossary term. Use the chosen word per locale (see .wbcom-i18n-variants.json and TRANSLATION-READINESS.md), then bin/i18n.sh", file=sys.stderr)
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
