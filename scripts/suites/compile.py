"""Rebuild the reviewed suite catalogue offline. No guest connection, installer or web input."""
from __future__ import annotations
import argparse
import hashlib
import itertools
import json
from collections import Counter, defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
DOC = ROOT / "docs/suites"
API = ROOT / "formlogic/backend"
DEST = API / "resources/suites/catalogue.v1.json"


def check(condition, message):
    if not condition:
        raise ValueError(message)


def read(path):
    return json.loads(path.read_bytes())


def compile_release():
    config = read(DOC / "design/suites.json")
    source = ROOT / "docs/connections/design/connections.json"
    ledger = read(ROOT / "docs/connections/ledger.json")
    baseline = hashlib.sha256(source.read_bytes()).hexdigest()
    check(baseline == config["baseline_sha256"] == ledger["design_sha256"], "Review inventory drift")
    evidence = {r["id"]: r for r in ledger["connections"]}
    data = read(source)
    apps = {k: {key: a[key] for key in ("id", "slug", "name")} for k, a in data["apps"].items()}
    original = {a["slug"] for a in apps.values()}
    check(len(apps) == len(original) == 250, "Ambiguous application identity")
    industries = read(API / "resources/catalogue-industries.json")
    slugs = {slug: k for k, item in industries.items() for slug in item["listings"]}
    check(len(slugs) == sum(len(i["listings"]) for i in industries.values()) == 281 and original <= slugs.keys(), "Listings")
    suites, presets, requested = {}, {}, defaultdict(list)
    for s in config["suites"]:
        slug, = [k for k, v in industries.items() if v["category"] == s["industry"]]
        item = {k: v for k, v in s.items() if k != "future"}
        check(s["home"] in s["core"]["apps"] and len(s["tiles"]) == 3, slug)
        suites[slug] = dict(item, slug=slug, public=industries[slug], optional_proposals=[])
        for p in [dict(s["core"], id=s["id"], kind="core"), *s["options"]]:
            key = p["id"]
            check(key not in presets and p["apps"] and set(p["apps"]) <= apps.keys(), key)
            check(len(set(p["routes"])) == len(p["routes"]) and len(set(p["apps"])) == len(p["apps"]), key)
            if p["kind"] != "core":
                check(p["selected"] is False and (p["kind"] == "extension") == bool(set(p["apps"]) & set(s["core"]["apps"])), key)
            presets[key] = p
            for rid in p["routes"]:
                requested[rid].append(key)
    check(len(suites) == 25 and Counter(p["kind"] for p in presets.values()) ==
          {"core": 25, "alternative": 84, "extension": 91}, "Preset counts")
    routes = {}
    for r in data["connections"]:
        key = r["id"]
        info = evidence[key]
        check(key.startswith("C") and not r["enabled"] and requested[key] and key not in routes, key)
        check(all(info[k] == r[k] for k in ("source", "destination", "purpose", "mode", "fields", "policies")), key)
        check(all({r["source"], r["destination"]} <= set(presets[p]["apps"]) for p in requested[key]), key)
        routes[key] = {k: r[k] for k in ("id", "source", "destination", "purpose", "fields", "mode", "policies", "enabled")}
        routes[key].update(requested_by=sorted(requested[key]), stage=info["stage"], workflow=info.get("runtime"),
                           limit=info.get("scope_note") or info["reason"] or info["approval"],
                           trigger=info.get("predicate") or "Explicit owner review required")
    check(routes.keys() == evidence.keys() == requested.keys() and len(routes) == 450 and
          sum(map(len, requested.values())) == 479, "Missing, extra or orphan routes")
    names = {i["slug"] + "-softn": i["name"] for i in read(ROOT / "formlogic/ui/src/data/starter-catalog.json")}
    names.update({"food-orders": "Food Orders", "dog-walking": "Dog Walking"})
    check(names.keys() == slugs.keys() - original, "Extension listings changed")
    for n, line in enumerate((DOC / "design/extension-designs.txt").read_text("utf8").splitlines(), 1):
        pair, purpose, fields, test = line.split("|")
        source_slug, target = pair.split()
        destination, key = "FL-" + target, f"X{n:03}"
        check(source_slug not in apps and destination in apps, key)
        apps[source_slug] = dict(id=source_slug, slug=source_slug, name=names[source_slug])
        suites[slugs[source_slug]]["optional_proposals"].append(key)
        routes[key] = dict(id=key, source=source_slug, destination=destination, purpose=purpose, mode="review-only",
                           fields=fields.split(","), policies=["explicit-review"], enabled=False, requested_by=[],
                           stage="proposal-only", workflow=None, limit=test, trigger="Explicit source selection required")
    check(len(apps) == 281 and len(routes) == 481, "Extension count")
    # Independent snapshots of the exact sets for every unordered pair including all singletons.
    pairs = hashlib.sha256()
    for a, b in itertools.combinations_with_replacement(sorted(presets), 2):
        row = [a, b] + [sorted(set(presets[a][k] + presets[b][k])) for k in ("apps", "routes")]
        pairs.update((json.dumps(row, separators=(",", ":")) + "\n").encode())
    return dict(revision="2.0.0", baseline=baseline, selectionsDigest=pairs.hexdigest(),
                suites=suites, apps=apps, routes=routes)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true")
    options = parser.parse_args()
    release = compile_release()
    text = json.dumps(release, indent=2, ensure_ascii=False) + "\n"
    digest = hashlib.sha256(text.encode()).hexdigest()
    print("25 industries, 281 listings, 200 presets, 19,900 pairs, 450 designs, 479 uses, 31 proposals", digest)
    if options.check:
        check(DEST.read_text("utf8") == text, "Release changed, review and rebuild")
        check(digest in (API / "src/Services/Suites/SuiteCatalogue.php").read_text("utf8"), "Unreviewed digest")
    else:
        DEST.write_bytes(text.encode())


if __name__ == "__main__":
    main()
