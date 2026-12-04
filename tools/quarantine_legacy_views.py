#!/usr/bin/env python3
"""
Quarantine legacy front-end Blade views that no live code renders.

Safety rules:
  1. Only files in the reviewed list below are touched.
  2. Every candidate is re-checked for a real render reference
     (view(), View::make(), Route::view(), @extends/@include/@component/@each)
     before anything moves. One hit aborts the whole run.
  3. Files are moved, never deleted, into a timestamped folder under
     work/quarantine/. A manifest records the original path, sha256 and size.
  4. A restore.py is written next to the manifest. Running it copies every
     file back and verifies the hash.

Usage:
    python3 tools/quarantine_legacy_views.py --dry-run
    python3 tools/quarantine_legacy_views.py
"""

import argparse
import hashlib
import json
import re
import shutil
import sys
from datetime import datetime, timezone
from pathlib import Path

PROJECT = Path(__file__).resolve().parent.parent
VIEWS = PROJECT / "resources" / "views"
QUARANTINE_ROOT = PROJECT / "work" / "quarantine"

# Reviewed 2026-11-30. Each entry was unreachable in the render graph
# (roots: real view() calls in app/ and routes/, plus every FM page), and a
# full text scan found no render reference outside the file itself.
CANDIDATES = [
    # Old AJAX fragments; the live endpoints return JSON or the cart/quickview
    # partials, which are not in this list.
    "frontend/layouts/ajax/cart_count.blade.php",
    "frontend/layouts/ajax/compare_count.blade.php",
    "frontend/layouts/ajax/mobilecart_qty.blade.php",
    "frontend/layouts/ajax/search.blade.php",
    "frontend/layouts/ajax/shipping_charge.blade.php",

    # Classic auth shells. Live auth pages are frontend/pages/auth/*.
    "frontend/layouts/customer/login.blade.php",
    "frontend/layouts/customer/register.blade.php",

    # Customer dashboard table fragments never included by a live page.
    "frontend/layouts/customer/partials/tables/payment-history.blade.php",
    "frontend/layouts/customer/partials/tables/product-reviews.blade.php",
    "frontend/layouts/customer/partials/tables/shipping-address.blade.php",
    "frontend/layouts/customer/partials/tables/tickets.blade.php",

    # The pre-migration classic layout. frontend/layouts/app.blade.php is live.
    "frontend/layouts/master.blade.php",

    # Old full-page layouts, superseded by frontend/pages/* + layouts/app.
    "frontend/layouts/pages/campaign/campaign.blade.php",
    "frontend/layouts/pages/campaigns.blade.php",
    "frontend/layouts/pages/cart.blade.php",
    "frontend/layouts/pages/category.blade.php",
    "frontend/layouts/pages/childcategory.blade.php",
    "frontend/layouts/pages/contact.blade.php",
    "frontend/layouts/pages/details.blade.php",
    "frontend/layouts/pages/details_new.blade.php",
    "frontend/layouts/pages/hotdeals.blade.php",
    "frontend/layouts/pages/index.blade.php",
    "frontend/layouts/pages/index_backup.blade.php",
    "frontend/layouts/pages/index_new.blade.php",
    "frontend/layouts/pages/landingpages/detail.blade.php",
    "frontend/layouts/pages/landingpages/index.blade.php",
    "frontend/layouts/pages/offers.blade.php",
    "frontend/layouts/pages/page.blade.php",
    "frontend/layouts/pages/search.blade.php",
    "frontend/layouts/pages/subcategory.blade.php",

    # Legacy page views with no route/controller lookup. The only remaining
    # mentions are FrontendTheme urlFor() map entries and comments.
    "frontend/pages/backpacks.blade.php",
    "frontend/pages/campaign/campaign.blade.php",
    "frontend/pages/hotdeals.blade.php",
    "frontend/pages/landingpages/detail.blade.php",
    "frontend/pages/main-categories.blade.php",
    "frontend/pages/subcategory.blade.php",
    "frontend/pages/track-order.blade.php",

    # Sections no live page includes.
    "frontend/sections/recently-viewed.blade.php",
    "frontend/sections/winter-sale.blade.php",
]

RENDER_PATTERNS = [
    r"view\s*\(\s*['\"]{name}['\"]",
    r"View::make\s*\(\s*['\"]{name}['\"]",
    r"Route::view\s*\([^)]*['\"]{name}['\"]",
    r"@(?:extends|include|includeIf|includeWhen|component|each)\s*\(\s*['\"]{name}['\"]",
]

SCAN_ROOTS = ["app", "routes", "resources/views"]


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
            if path.is_file() and path.suffix in {".php"}:
                files.append(path)
    return files


def view_name(relative: str) -> str:
    return relative[: -len(".blade.php")].replace("/", ".")


def references(name: str, files: list[Path], exclude: Path) -> list[str]:
    patterns = [re.compile(pattern.format(name=re.escape(name))) for pattern in RENDER_PATTERNS]
    hits = []
    for path in files:
        if path.resolve() == exclude.resolve():
            continue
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


def dynamic_lookups(files: list[Path]) -> tuple[list[str], list[str]]:
    """Runtime-built view names are reviewed, not guessed.

    Returns (unreviewed, reviewed). Only the reviewed forms below are allowed:
    the landing-page template namespace ('templates.*') and the two homepage
    card partials chosen by FrontendController::homeSectionProducts(). Every
    other dynamic lookup aborts the cleanup.
    """
    dynamic = re.compile(
        r"\bview\s*\(\s*['\"]frontend\.[^'\"]*['\"]\s*\."
        r"|@(?:extends|include|component)\s*\(\s*['\"]frontend\.[^'\"]*['\"]\s*\."
        r"|\bview\s*\(\s*\$"
        r"|@(?:extends|include|component)\s*\(\s*\$"
    )
    reviewed_markers = [
        "view($templateView",
        "view($view, ['products' => $products])",
    ]
    unreviewed, reviewed = [], []
    for path in files:
        try:
            text = path.read_text(encoding="utf-8", errors="ignore")
        except OSError:
            continue
        for number, line in enumerate(text.splitlines(), 1):
            if not dynamic.search(line):
                continue
            hit = f"{path.relative_to(PROJECT)}:{number}: {line.strip()[:160]}"
            if any(marker in line for marker in reviewed_markers):
                reviewed.append(hit)
            else:
                unreviewed.append(hit)
    return unreviewed, reviewed


RESTORE_TEMPLATE = '''#!/usr/bin/env python3
"""Restore the views recorded in manifest.json and verify every hash."""
import hashlib
import json
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
PROJECT = HERE.parent.parent.parent
MANIFEST = json.loads((HERE / "manifest.json").read_text(encoding="utf-8"))


def sha256(path):
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


failed = 0
for entry in MANIFEST["entries"]:
    source = HERE / entry["quarantined"]
    # Manifest paths are relative to resources/views, not the project root.
    target = PROJECT / "resources" / "views" / entry["original"]
    if not source.is_file():
        print(f"MISSING {source}")
        failed += 1
        continue
    if sha256(source) != entry["sha256"]:
        print(f"HASH_MISMATCH {source}")
        failed += 1
        continue
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(source, target)
    if sha256(target) != entry["sha256"]:
        print(f"RESTORE_HASH_MISMATCH {target}")
        failed += 1
    else:
        print(f"RESTORED {entry['original']}")

sys.exit(1 if failed else 0)
'''


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    files = scan_files()
    unreviewed, reviewed = dynamic_lookups(files)
    if unreviewed:
        print("QUARANTINE_ABORT dynamic view lookup found; review manually")
        for hit in unreviewed:
            print("  -", hit)
        return 1
    for hit in reviewed:
        print(f"DYNAMIC_REVIEWED {hit}")

    checked = []
    for relative in CANDIDATES:
        path = VIEWS / relative
        if not path.is_file():
            print(f"QUARANTINE_ABORT missing candidate: {relative}")
            return 1
        name = view_name(relative)
        hits = references(name, files, path)
        if hits:
            print(f"QUARANTINE_ABORT live reference to {relative}")
            for hit in hits:
                print("  -", hit)
            return 1
        checked.append((relative, path, name, sha256(path), path.stat().st_size))

    if args.dry_run:
        for relative, _, name, digest, size in checked:
            print(f"WOULD_QUARANTINE {relative} bytes={size} sha256={digest[:12]} refs=0")
        print(f"QUARANTINE_DRY_RUN_OK candidates={len(checked)}")
        return 0

    stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    folder = QUARANTINE_ROOT / f"legacy-frontend-views-{stamp}"
    files_dir = folder / "files"
    files_dir.mkdir(parents=True, exist_ok=False)

    entries = []
    for relative, path, name, digest, size in checked:
        target = files_dir / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.move(str(path), str(target))
        entries.append({
            "original": relative,
            "quarantined": str(target.relative_to(folder)),
            "view": name,
            "sha256": digest,
            "bytes": size,
            "references_checked": 0,
            "reason": "unreachable in the render graph; no view()/@include/@extends reference",
        })

    manifest = {
        "created_at": datetime.now(timezone.utc).isoformat(),
        "project": PROJECT.name,
        "reason": "legacy front-end Blade cleanup requested by the project owner",
        "count": len(entries),
        "restore": "python3 restore.py",
        "entries": entries,
    }
    manifest_path = folder / "manifest.json"
    manifest_path.write_text(json.dumps(manifest, indent=2), encoding="utf-8")
    (folder / "restore.py").write_text(RESTORE_TEMPLATE, encoding="utf-8")

    print(f"QUARANTINE_OK moved={len(entries)} manifest={manifest_path.relative_to(PROJECT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
