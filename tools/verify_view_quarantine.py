#!/usr/bin/env python3
"""
Verify the reversible quarantine of legacy front-end Blade views.

Checks, in order:
  1. manifest count matches its entries and covers at least 30 files;
  2. every original path is gone;
  3. every quarantined file exists, is non-empty and matches its sha256;
  4. a restore.py exists next to the manifest;
  5. no live render reference (view(), View::make(), Route::view(),
     @extends/@include/@component/@each) points at a quarantined view.

Usage:
    python3 tools/verify_view_quarantine.py --manifest work/quarantine/.../manifest.json

Exit 0 prints VIEW_QUARANTINE_OK; any violation prints VIEW_QUARANTINE_FAIL.
"""

import argparse
import hashlib
import json
import re
import sys
from pathlib import Path

PROJECT = Path(__file__).resolve().parent.parent
SCAN_ROOTS = ["app", "routes", "resources/views"]
REQUIRED = {
    "frontend/layouts/master.blade.php",
    "frontend/pages/backpacks.blade.php",
    "frontend/pages/main-categories.blade.php",
    "frontend/pages/subcategory.blade.php",
    "frontend/pages/track-order.blade.php",
    "frontend/sections/winter-sale.blade.php",
}
RENDER_PATTERNS = [
    r"view\s*\(\s*['\"]{name}['\"]",
    r"View::make\s*\(\s*['\"]{name}['\"]",
    r"Route::view\s*\([^)]*['\"]{name}['\"]",
    r"@(?:extends|include|includeIf|includeWhen|component|each)\s*\(\s*['\"]{name}['\"]",
]

FAILURES = []


def fail(message: str) -> None:
    FAILURES.append(message)


def sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def scan_files() -> list[Path]:
    files = []
    for root in SCAN_ROOTS:
        base = PROJECT / root
        if not base.exists():
            continue
        for path in base.rglob("*"):
            if path.is_file() and path.suffix == ".php":
                files.append(path)
    return files


def references(name: str, files: list[Path]) -> list[str]:
    patterns = [re.compile(pattern.format(name=re.escape(name))) for pattern in RENDER_PATTERNS]
    hits = []
    for path in files:
        try:
            text = path.read_text(encoding="utf-8", errors="ignore")
        except OSError:
            continue
        if name not in text:
            continue
        for number, line in enumerate(text.splitlines(), 1):
            if any(pattern.search(line) for pattern in patterns):
                hits.append(f"{path.relative_to(PROJECT)}:{number}: {line.strip()[:160]}")
    return hits


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--manifest", required=True)
    args = parser.parse_args()

    manifest_path = Path(args.manifest)
    if not manifest_path.is_file():
        print(f"VIEW_QUARANTINE_FAIL manifest not found: {manifest_path}")
        return 1

    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    entries = manifest.get("entries") or []
    folder = manifest_path.parent

    if manifest.get("count") != len(entries):
        fail(f"manifest count={manifest.get('count')} but entries={len(entries)}")
    if len(entries) < 30:
        fail(f"manifest covers only {len(entries)} files; expected at least 30")

    originals = {entry.get("original") for entry in entries}
    for required in sorted(REQUIRED - originals):
        fail(f"required dead view is not in the manifest: {required}")

    for entry in entries:
        original = PROJECT / entry["original"]
        quarantined = folder / entry["quarantined"]

        if original.exists():
            fail(f"original still exists: {entry['original']}")
        if not quarantined.is_file():
            fail(f"quarantined file missing: {entry['quarantined']}")
            continue
        if quarantined.stat().st_size != entry["bytes"]:
            fail(f"size mismatch: {entry['original']}")
        if sha256(quarantined) != entry["sha256"]:
            fail(f"sha256 mismatch: {entry['original']}")

    restore = folder / "restore.py"
    if not restore.is_file():
        fail("restore.py is missing next to the manifest")

    files = scan_files()
    for entry in entries:
        hits = references(entry["view"], files)
        if hits:
            fail(f"live render reference to {entry['view']}: {hits[0]}")

    if FAILURES:
        print(f"VIEW_QUARANTINE_FAIL entries={len(entries)} failures={len(FAILURES)}")
        for failure in FAILURES:
            print(f"  - {failure}")
        return 1

    print(f"VIEW_QUARANTINE_OK entries={len(entries)} manifest={manifest_path}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
