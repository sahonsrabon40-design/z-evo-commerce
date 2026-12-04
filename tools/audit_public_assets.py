#!/usr/bin/env python
"""Conservative public-asset audit and reversible quarantine.

Only files outside the live classic template, FM template, landing page,
admin bundle, uploads/storage and seeder-owned directories are considered.
A candidate is quarantined only when its exact path, leading-slash path,
basename or directory prefix is absent from the project text corpus.

Usage:
  python tools/audit_public_assets.py
  python tools/audit_public_assets.py --verify
  python tools/audit_public_assets.py --restore work/2026/public-asset-quarantine-<id>.json
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import shutil
import sys
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PUBLIC = ROOT / "public"
WORK = ROOT / "work" / "2026"
QUARANTINE = WORK / "public"
AUDIT_JSON = ROOT / "work" / "audit" / "admin-ui-audit.json"
REPORT = WORK / "public-asset-audit.md"

# Live or data-owned trees. Nothing under these prefixes is ever moved.
PROTECTED_PREFIXES = (
    "uploads/",
    "storage/",
    "seed-assets/",
    "admin/",
    "frontend/",
    "assets/templates/basic/",
    "assets/global/",
    "assets/css/",
    "assets/js/",
    "assets/font/",
    "assets/errors/",
    "assets/images/",
    "img/",
    "branding/",
)
PROTECTED_ROOT_FILES = {"index.php", ".htaccess", "robots.txt", "favicon.ico"}

# The only files the current audit can prove are unused. Every entry is
# re-checked against the corpus before it is moved.
CANDIDATES = (
    "fm-footer-check.html",
    "assets/files/sample.xlsx",
    "assets/files/template.xlsx",
)

TEXT_EXTENSIONS = {
    ".php", ".blade.php", ".js", ".mjs", ".css", ".json", ".html",
    ".htm", ".txt", ".md", ".xml", ".env", ".example", ".yml", ".yaml",
}
CORPUS_DIRS = ("app", "resources", "routes", "config", "database")
CORPUS_ROOT_FILES = ("composer.json", "package.json", ".env.example")
MAX_TEXT_BYTES = 2 * 1024 * 1024


def sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def is_text(path: Path) -> bool:
    name = path.name.lower()
    if name.endswith(".blade.php"):
        return True
    return path.suffix.lower() in TEXT_EXTENSIONS


def corpus_texts() -> list[tuple[str, str]]:
    entries: list[tuple[str, str]] = []
    roots = [ROOT / name for name in CORPUS_DIRS]
    roots.append(PUBLIC)
    for root in roots:
        if not root.exists():
            continue
        for path in root.rglob("*"):
            if not path.is_file() or not is_text(path):
                continue
            try:
                if path.stat().st_size > MAX_TEXT_BYTES:
                    continue
                entries.append((str(path.relative_to(ROOT)), path.read_text(encoding="utf-8", errors="ignore")))
            except OSError:
                continue
    for name in CORPUS_ROOT_FILES:
        path = ROOT / name
        if path.is_file():
            entries.append((name, path.read_text(encoding="utf-8", errors="ignore")))
    return entries


def references_for(rel: str, corpus: list[tuple[str, str]]) -> list[str]:
    """Return corpus files that mention the candidate path or its basename."""
    basename = Path(rel).name
    needles = {rel, "/" + rel, basename}
    parent = str(Path(rel).parent)
    if parent and parent != ".":
        needles.add(parent + "/")
    hits: list[str] = []
    for name, text in corpus:
        for needle in needles:
            if needle and needle in text:
                hits.append(name)
                break
    return sorted(set(hits))


def protected(rel: str) -> bool:
    if rel in PROTECTED_ROOT_FILES:
        return True
    return any(rel.startswith(prefix) for prefix in PROTECTED_PREFIXES)


def latest_manifest() -> Path | None:
    files = sorted(WORK.glob("public-asset-quarantine-*.json"), key=lambda p: p.stat().st_mtime)
    return files[-1] if files else None


def load_audit_counts() -> dict:
    if not AUDIT_JSON.exists():
        return {}
    try:
        data = json.loads(AUDIT_JSON.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        return {}
    assets = data.get("assets", {})

    def count(value):
        if isinstance(value, int):
            return value
        if isinstance(value, list):
            return len(value)
        return 0

    return {
        "public_files": count(assets.get("public_files")),
        "corpus_files": count(assets.get("corpus_files")),
        "referenced": count(assets.get("referenced")),
        "needs_review": count(assets.get("needs_review")),
        "safe_to_delete": count(assets.get("safe_to_delete")),
    }


def write_report(manifest: dict, skipped: list[dict], audit_counts: dict) -> None:
    lines = [
        "# Public asset audit",
        "",
        f"- Generated: {manifest['created_at']}",
        f"- Project root: `{ROOT}`",
        f"- Public files scanned: {audit_counts.get('public_files', 'n/a')}",
        f"- Corpus files scanned: {audit_counts.get('corpus_files', 'n/a')}",
        f"- Statically referenced: {audit_counts.get('referenced', 'n/a')}",
        f"- Needs review (live, DB, seeder, dynamic): {audit_counts.get('needs_review', 'n/a')}",
        f"- Safe to delete under the old rule: {audit_counts.get('safe_to_delete', 'n/a')}",
        f"- Quarantined now: {manifest['count']} files, {manifest['bytes']} bytes",
        "",
        "## Quarantined files",
        "",
        "| Path | Bytes | SHA-256 |",
        "| --- | ---: | --- |",
    ]
    for item in manifest["items"]:
        lines.append(f"| `{item['path']}` | {item['bytes']} | `{item['sha256'][:16]}...` |")
    lines += [
        "",
        "## Protected prefixes (never moved)",
        "",
    ]
    for prefix in PROTECTED_PREFIXES:
        lines.append(f"- `{prefix}`")
    lines += [
        "",
        "## Why the rest stayed",
        "",
        "The old audit lists 735 review files. They are kept because they are",
        "inside the live classic template (`assets/templates/basic`), the FM",
        "template (`frontend`, `img/fm_*`), the landing page",
        "(`frontend/landing`), the admin bundle (`admin/assets`), the uploads or",
        "storage trees, or a seeder-owned tree (`seed-assets`, `branding`).",
        "Moving any of them would repeat the previous admin/frontend break.",
        "",
        "## Method and limits",
        "",
        "A file is quarantined only when its exact path, leading-slash path,",
        "basename and parent directory prefix are absent from every text file",
        "under `app`, `resources`, `routes`, `config`, `database` and `public`.",
        "The move keeps the original relative path under `work/2026/public/`",
        "and records the SHA-256, so `--restore` can put it back byte-for-byte.",
        "This is a static-reference audit; dynamic database values are protected",
        "by the prefix rule instead of being guessed.",
        "",
        "## Restore",
        "",
        "```bash",
        f"python tools/audit_public_assets.py --restore {manifest['manifest_path']}",
        "```",
    ]
    if skipped:
        lines += ["", "## Skipped candidates (reference found)", ""]
        for item in skipped:
            lines.append(f"- `{item['path']}`: {', '.join(item['references'][:5])}")
    REPORT.write_text("\n".join(lines) + "\n", encoding="utf-8")


def run_audit() -> int:
    WORK.mkdir(parents=True, exist_ok=True)
    QUARANTINE.mkdir(parents=True, exist_ok=True)
    corpus = corpus_texts()
    audit_counts = load_audit_counts()
    items: list[dict] = []
    skipped: list[dict] = []

    for rel in CANDIDATES:
        source = PUBLIC / rel
        if not source.is_file():
            continue
        if protected(rel):
            skipped.append({"path": rel, "references": ["protected prefix"]})
            continue
        refs = references_for(rel, corpus)
        if refs:
            skipped.append({"path": rel, "references": refs})
            continue
        digest = sha256(source)
        size = source.stat().st_size
        dest = QUARANTINE / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        if dest.exists():
            if sha256(dest) != digest:
                print(f"FAIL: quarantine already exists with a different hash: {rel}")
                return 1
            source.unlink()
        else:
            shutil.move(str(source), str(dest))
        items.append({
            "path": rel,
            "quarantine_path": str(dest.relative_to(ROOT)),
            "bytes": size,
            "sha256": digest,
            "references": [],
        })

    stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    manifest_path = WORK / f"public-asset-quarantine-{stamp}.json"
    manifest = {
        "created_at": datetime.now(timezone.utc).isoformat(),
        "root": str(ROOT),
        "count": len(items),
        "bytes": sum(item["bytes"] for item in items),
        "manifest_path": str(manifest_path.relative_to(ROOT)),
        "items": items,
        "skipped": skipped,
    }
    manifest_path.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    write_report(manifest, skipped, audit_counts)
    print(f"MOVED count={manifest['count']} bytes={manifest['bytes']} manifest={manifest_path.relative_to(ROOT)}")
    if skipped:
        print(f"SKIPPED count={len(skipped)}")
    return 0


def run_verify() -> int:
    manifest_path = latest_manifest()
    if not manifest_path:
        print("FAIL: no quarantine manifest found")
        return 1
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    if manifest.get("count") != len(manifest.get("items", [])):
        print("FAIL: manifest count does not match items")
        return 1
    for item in manifest["items"]:
        dest = ROOT / item["quarantine_path"]
        source = PUBLIC / item["path"]
        if not dest.is_file():
            print(f"FAIL: missing quarantined file {item['path']}")
            return 1
        if sha256(dest) != item["sha256"]:
            print(f"FAIL: hash mismatch {item['path']}")
            return 1
        if source.exists():
            print(f"FAIL: original path still exists {item['path']}")
            return 1
        if item.get("references"):
            print(f"FAIL: moved file has references {item['path']}")
            return 1
    if not REPORT.is_file():
        print("FAIL: audit report missing")
        return 1
    print(f"ASSET_AUDIT_OK count={manifest['count']} bytes={manifest['bytes']} manifest={manifest_path.relative_to(ROOT)}")
    return 0


def run_restore(manifest_arg: str) -> int:
    manifest_path = (ROOT / manifest_arg).resolve()
    if not manifest_path.is_file():
        print(f"FAIL: manifest not found: {manifest_arg}")
        return 1
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    restored = 0
    restored_bytes = 0
    for item in manifest.get("items", []):
        dest = ROOT / item["quarantine_path"]
        source = PUBLIC / item["path"]
        if not dest.is_file():
            if source.is_file() and sha256(source) == item["sha256"]:
                continue
            print(f"FAIL: quarantined file missing {item['path']}")
            return 1
        if sha256(dest) != item["sha256"]:
            print(f"FAIL: hash mismatch before restore {item['path']}")
            return 1
        source.parent.mkdir(parents=True, exist_ok=True)
        if source.exists():
            if sha256(source) != item["sha256"]:
                print(f"FAIL: original exists with a different hash {item['path']}")
                return 1
            dest.unlink()
        else:
            shutil.move(str(dest), str(source))
        if sha256(source) != item["sha256"]:
            print(f"FAIL: hash mismatch after restore {item['path']}")
            return 1
        restored += 1
        restored_bytes += item["bytes"]
    print(f"RESTORE_VERIFIED count={restored} bytes={restored_bytes}")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--verify", action="store_true")
    parser.add_argument("--restore", metavar="MANIFEST")
    args = parser.parse_args()
    if args.restore:
        return run_restore(args.restore)
    if args.verify:
        return run_verify()
    return run_audit()


if __name__ == "__main__":
    sys.exit(main())
