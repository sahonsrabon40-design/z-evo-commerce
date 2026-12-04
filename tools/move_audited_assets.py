#!/usr/bin/env python3
"""Move audited safe-to-delete public assets into work/2026 without deleting.

The source list is work/audit/admin-ui-audit.json (assets.safe_to_delete).
Each file keeps its path relative to public/ under work/2026/public/.
A manifest with sha256 lets the move be reversed with --restore.

Usage:
  python3 tools/move_audited_assets.py --dry-run
  python3 tools/move_audited_assets.py
  python3 tools/move_audited_assets.py --verify
  python3 tools/move_audited_assets.py --restore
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
REPORT = ROOT / "work" / "audit" / "admin-ui-audit.json"
DEST_ROOT = ROOT / "work" / "2026"
DEST_PUBLIC = DEST_ROOT / "public"
MANIFEST = DEST_ROOT / "moved-assets-manifest.json"

TEXT_EXTENSIONS = {
    ".php",
    ".js",
    ".css",
    ".json",
    ".html",
    ".txt",
    ".md",
    ".xml",
    ".yml",
    ".yaml",
    ".env",
}
SCAN_ROOTS = ["app", "resources", "routes", "config", "database", "public", "tests"]
SKIP_DIRS = {".git", "node_modules", "vendor", "work", "storage"}


def sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def load_candidates() -> list[dict]:
    if not REPORT.is_file():
        raise SystemExit(f"REPORT_MISSING {REPORT}")
    data = json.loads(REPORT.read_text(encoding="utf-8"))
    items = (data.get("assets") or {}).get("safe_to_delete") or []
    if not items:
        raise SystemExit("NO_SAFE_ASSETS in report")
    candidates = []
    for item in items:
        rel = str(item["path"]).replace("\\", "/").lstrip("/")
        if not rel or rel.startswith("../") or ".." in rel.split("/"):
            raise SystemExit(f"BAD_PATH {rel}")
        src = PUBLIC / rel
        if not src.is_file():
            raise SystemExit(f"MISSING_SOURCE {rel}")
        size = int(item["bytes"])
        if src.stat().st_size != size:
            raise SystemExit(f"SIZE_MISMATCH {rel}")
        candidates.append({"path": rel, "bytes": size, "source": src})
    return candidates


def reference_hits(candidates: list[dict]) -> list[tuple[str, str]]:
    bases = [Path(candidate["path"]).name for candidate in candidates]
    if len(bases) != len(set(bases)):
        raise SystemExit("DUPLICATE_BASENAME in safe list; resolve before moving")
    pattern = re.compile(
        "|".join(re.escape(base) for base in sorted(set(bases), key=len, reverse=True))
    )
    candidate_files = {candidate["source"].resolve() for candidate in candidates}
    hits: list[tuple[str, str]] = []
    for root_name in SCAN_ROOTS:
        root = ROOT / root_name
        if not root.exists():
            continue
        for dirpath, dirnames, filenames in os.walk(root):
            dirnames[:] = [name for name in dirnames if name not in SKIP_DIRS]
            for name in filenames:
                full = Path(dirpath) / name
                if full.resolve() in candidate_files:
                    continue
                if full.suffix.lower() not in TEXT_EXTENSIONS and not name.endswith(".blade.php"):
                    continue
                try:
                    text = full.read_text(encoding="utf-8", errors="ignore")
                except OSError:
                    continue
                for match in pattern.finditer(text):
                    hits.append((str(full.relative_to(ROOT)), match.group(0)))
    return hits


def build_manifest(candidates: list[dict]) -> dict:
    files = []
    for candidate in candidates:
        dest = DEST_PUBLIC / candidate["path"]
        files.append(
            {
                "path": candidate["path"],
                "source": str(Path("public") / candidate["path"]),
                "dest": str(dest.relative_to(ROOT)),
                "bytes": candidate["bytes"],
                "sha256": sha256(candidate["source"]),
            }
        )
    return {
        "status": "moving",
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "source_report": str(REPORT.relative_to(ROOT)),
        "dest_root": str(DEST_PUBLIC.relative_to(ROOT)),
        "count": len(files),
        "bytes": sum(entry["bytes"] for entry in files),
        "files": files,
    }


def write_manifest(manifest: dict) -> None:
    DEST_ROOT.mkdir(parents=True, exist_ok=True)
    tmp = MANIFEST.with_suffix(".tmp")
    tmp.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    os.replace(tmp, MANIFEST)


def verify_manifest(manifest_path: Path = MANIFEST, quiet: bool = False) -> bool:
    if not manifest_path.is_file():
        print(f"MANIFEST_MISSING {manifest_path}", file=sys.stderr)
        return False
    data = json.loads(manifest_path.read_text(encoding="utf-8"))
    files = data.get("files") or []
    errors: list[str] = []
    if data.get("status") != "moved":
        errors.append(f"status is {data.get('status')!r}, expected 'moved'")
    if data.get("count") != len(files):
        errors.append("count does not match files length")
    if data.get("bytes") != sum(int(entry.get("bytes", 0)) for entry in files):
        errors.append("bytes does not match file sum")
    dest_root = DEST_PUBLIC.resolve()
    for entry in files:
        rel = entry.get("path", "")
        if not rel or ".." in Path(rel).parts:
            errors.append(f"bad path {rel!r}")
            continue
        dest = (ROOT / entry.get("dest", "")).resolve()
        source = (ROOT / entry.get("source", "")).resolve()
        try:
            dest.relative_to(dest_root)
        except ValueError:
            errors.append(f"dest outside {dest_root}: {dest}")
        if not dest.is_file():
            errors.append(f"dest missing {dest}")
            continue
        if dest.stat().st_size != int(entry.get("bytes", -1)):
            errors.append(f"size mismatch {dest}")
        if sha256(dest) != entry.get("sha256"):
            errors.append(f"sha256 mismatch {dest}")
        if source.exists():
            errors.append(f"source still exists {source}")
    if errors:
        for error in errors[:20]:
            print(f"VERIFY_FAIL {error}", file=sys.stderr)
        return False
    if not quiet:
        print(f"MOVE_VERIFIED count={len(files)} bytes={data['bytes']}")
    return True


def do_move(candidates: list[dict]) -> int:
    if MANIFEST.exists():
        if verify_manifest(quiet=True):
            data = json.loads(MANIFEST.read_text(encoding="utf-8"))
            print(f"MOVED count={data['count']} bytes={data['bytes']} already=true")
            return 0
        print(
            "PARTIAL_OR_INVALID_MANIFEST; inspect work/2026/moved-assets-manifest.json "
            "or run --restore",
            file=sys.stderr,
        )
        return 1
    hits = reference_hits(candidates)
    if hits:
        print(f"REFERENCE_HITS {len(hits)}", file=sys.stderr)
        for path, base in hits[:20]:
            print(f"  {path} contains {base}", file=sys.stderr)
        return 1
    manifest = build_manifest(candidates)
    write_manifest(manifest)
    moved = 0
    for entry in manifest["files"]:
        src = ROOT / entry["source"]
        dst = ROOT / entry["dest"]
        if dst.exists():
            print(f"DEST_EXISTS {dst}", file=sys.stderr)
            return 1
        dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.move(str(src), str(dst))
        moved += 1
    manifest["status"] = "moved"
    manifest["moved_at"] = datetime.now(timezone.utc).isoformat()
    write_manifest(manifest)
    print(f"MOVED count={moved} bytes={manifest['bytes']} dest={manifest['dest_root']}")
    return 0


def do_restore() -> int:
    if not MANIFEST.is_file():
        print("MANIFEST_MISSING", file=sys.stderr)
        return 1
    data = json.loads(MANIFEST.read_text(encoding="utf-8"))
    restored = 0
    for entry in data.get("files", []):
        src = ROOT / entry["source"]
        dst = ROOT / entry["dest"]
        if src.exists():
            print(f"SOURCE_EXISTS {src}", file=sys.stderr)
            return 1
        if not dst.is_file():
            print(f"DEST_MISSING {dst}", file=sys.stderr)
            return 1
        src.parent.mkdir(parents=True, exist_ok=True)
        shutil.move(str(dst), str(src))
        restored += 1
    stamp = int(datetime.now().timestamp())
    archived = MANIFEST.with_name(f"moved-assets-manifest.restored-{stamp}.json")
    os.replace(MANIFEST, archived)
    print(f"RESTORED count={restored} manifest={archived.relative_to(ROOT)}")
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group()
    group.add_argument("--verify", action="store_true", help="verify the manifest and moved files")
    group.add_argument("--restore", action="store_true", help="move every file back to public/")
    group.add_argument("--dry-run", action="store_true", help="scan and list without writing")
    args = parser.parse_args(argv)
    if args.verify:
        return 0 if verify_manifest() else 1
    if args.restore:
        return do_restore()
    candidates = load_candidates()
    if args.dry_run:
        hits = reference_hits(candidates)
        total = sum(candidate["bytes"] for candidate in candidates)
        print(f"DRY_RUN count={len(candidates)} bytes={total} reference_hits={len(hits)}")
        for candidate in candidates:
            print(f"  {candidate['path']} {candidate['bytes']}")
        for path, base in hits[:20]:
            print(f"  HIT {path} contains {base}")
        return 0 if not hits else 1
    return do_move(candidates)


if __name__ == "__main__":
    sys.exit(main())
