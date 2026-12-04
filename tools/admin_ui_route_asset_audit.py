#!/usr/bin/env python3
"""
admin_ui_route_asset_audit.py - the admin's three leftovers in one pass.

    python3 tools/admin_ui_route_asset_audit.py --section tables
    python3 tools/admin_ui_route_asset_audit.py --section columns
    python3 tools/admin_ui_route_asset_audit.py --section buttons
    python3 tools/admin_ui_route_asset_audit.py --section routes
    python3 tools/admin_ui_route_asset_audit.py --section assets
    python3 tools/admin_ui_route_asset_audit.py --verify

What it reads
    resources/views/backEnd/**/*.blade.php   table, column and button classes
    routes/web.php                           test/debug and unreasonable routes
    public/**                                assets no live code references

What it writes
    work/audit/admin-ui-audit.json           machine-readable evidence
    work/audit/admin-ui-audit.md             the same evidence for a human

The comparison is explicit: the modal (most frequent) table signature is the
canonical baseline, every table is compared against it, and the button
vocabulary is the one the shared component already emits. Nothing is called
"old" unless the script can show the class next to the baseline it departs
from.
"""
from __future__ import annotations

import argparse
import json
import os
import posixpath
import re
import sys
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
VIEWS = ROOT / "resources" / "views" / "backEnd"
ROUTES = ROOT / "routes" / "web.php"
PUBLIC = ROOT / "public"
REPORT_DIR = ROOT / "work" / "audit"
DEFAULT_JSON = REPORT_DIR / "admin-ui-audit.json"
DEFAULT_MD = REPORT_DIR / "admin-ui-audit.md"

ATTR = re.compile(r"""([\w:-]+)\s*=\s*(["'])(.*?)\2""", re.S)
BLADE_EXPR = re.compile(r"\{\{.*?\}\}", re.S)
BLADE_DIRECTIVE = re.compile(r"@\w+\s*(?:\([^)]*\))?", re.S)
BAD_TOKEN_CHARS = set("{}()$@'\"?:[]!<>")


def line_of(src: str, offset: int) -> int:
    return src.count("\n", 0, offset) + 1


def attrs_of(text: str) -> dict[str, str]:
    return {k.lower(): v for k, _, v in ATTR.findall(text)}


def static_tokens(value: str) -> list[str]:
    """Class tokens a browser could actually see, with Blade expressions gone."""
    text = BLADE_EXPR.sub(" ", value)
    text = BLADE_DIRECTIVE.sub(" ", text)
    out: list[str] = []
    for token in text.split():
        if any(ch in BAD_TOKEN_CHARS for ch in token):
            continue
        out.append(token)
    return out


def iter_open_tags(src: str, pattern: re.Pattern[str]):
    """Yield (tag, offset, attributes_text) with {{ }} treated as one unit."""
    for match in pattern.finditer(src):
        i = match.end()
        depth = 0
        while i < len(src):
            if src.startswith("{{", i):
                depth += 1
                i += 2
                continue
            if src.startswith("}}", i) and depth:
                depth -= 1
                i += 2
                continue
            if src[i] == ">" and depth == 0:
                break
            i += 1
        yield match.group(0).lower(), match.start(), src[match.end():i]


# ---------------------------------------------------------------------------
# tables and columns
# ---------------------------------------------------------------------------

TABLE_OPEN = re.compile(r"<table\b", re.I)
TH_OPEN = re.compile(r"<th\b", re.I)
TD_OPEN = re.compile(r"<td\b", re.I)

LEGACY_TABLE = {
    "table-bordered",
    "table-striped",
    "table-borderless",
    "table-sm",
    "nowrap",
    "rounded-0",
}
TABLE_KNOWN = {
    "table",
    "table-hover",
    "table-dark",
    "table-light",
    "table-active",
    "table-responsive",
    "table-sm",
    "table-bordered",
    "table-striped",
    "table-borderless",
    "nowrap",
    "rounded-0",
    "align-middle",
    "align-top",
    "align-bottom",
    "mb-0",
    "w-100",
    "w-auto",
    "w-75",
    "w-50",
    "mw-100",
    "caption-top",
    "small",
    "table-variants",
    "table-variant-list",
}


def is_table_utility(token: str) -> bool:
    if token in TABLE_KNOWN:
        return True
    return bool(
        re.match(
            r"^(?:w|mw|d|flex|justify|align|text|border|gap|order|float|position|top|bottom|start|end|overflow|m[btsexy]?|p[btsexy]?)-",
            token,
        )
    )


def jaccard(a: set[str], b: set[str]) -> float:
    if not a and not b:
        return 1.0
    return len(a & b) / len(a | b)


def view_context(rel: str) -> str:
    """A print sheet and an email are allowed a different table than a list."""
    path = rel.lower()
    if "/email/" in path or "/mail/" in path:
        return "email"
    if any(token in path for token in ("print", "invoice", "receipt", "label", "courier_send")):
        return "print"
    if any(
        token in path
        for token in (
            "index",
            "manage",
            "list",
            "pending",
            "blocked",
            "usage",
            "ledger",
            "search",
            "dashboard",
            "visitors",
            "reports/",
            "analytics/",
        )
    ):
        return "list"
    return "detail"


def context_severity(context: str) -> str:
    if context in {"print", "email"}:
        return "info"
    if context == "list":
        return "high"
    return "review"


def scan_tables() -> dict:
    records: list[dict] = []
    columns: list[dict] = []
    files = sorted(VIEWS.rglob("*.blade.php"))

    for path in files:
        rel = path.relative_to(ROOT).as_posix()
        src = path.read_text(encoding="utf-8", errors="ignore")

        context = view_context(rel)
        for _, offset, attr_text in iter_open_tags(src, TABLE_OPEN):
            a = attrs_of(attr_text)
            tokens = static_tokens(a.get("class", ""))
            records.append(
                {
                    "file": rel,
                    "line": line_of(src, offset),
                    "context": context,
                    "severity": context_severity(context),
                    "classes": tokens,
                    "signature": " ".join(tokens),
                }
            )

        for tag, pattern in (("th", TH_OPEN), ("td", TD_OPEN)):
            for _, offset, attr_text in iter_open_tags(src, pattern):
                a = attrs_of(attr_text)
                tokens = static_tokens(a.get("class", ""))
                if not tokens:
                    continue
                columns.append(
                    {
                        "file": rel,
                        "line": line_of(src, offset),
                        "context": context,
                        "severity": context_severity(context),
                        "tag": tag,
                        "classes": tokens,
                        "signature": " ".join(tokens),
                    }
                )

    signatures = Counter(r["signature"] for r in records)
    canonical, canonical_count = ("", 0)
    if signatures:
        canonical, canonical_count = signatures.most_common(1)[0]
    canonical_set = set(canonical.split())

    doc_freq: Counter[str] = Counter()
    for record in records:
        doc_freq.update(set(record["classes"]))
    core = [
        token
        for token, count in doc_freq.items()
        if count >= max(3, int(len(records) * 0.5))
    ]
    core.sort(key=lambda token: (-doc_freq[token], token))

    deviations: list[dict] = []
    for record in records:
        token_set = set(record["classes"])
        flags: list[dict] = []
        missing = [token for token in core if token not in token_set]
        if missing:
            flags.append({"code": "missing_core", "tokens": missing})
        legacy = sorted(token_set & LEGACY_TABLE)
        if legacy:
            flags.append({"code": "legacy_token", "tokens": legacy})
        unknown = sorted(
            token
            for token in token_set
            if token not in TABLE_KNOWN and not is_table_utility(token)
        )
        if unknown:
            flags.append({"code": "unknown_token", "tokens": unknown})
        distance = round(1.0 - jaccard(token_set, canonical_set), 3)
        if record["signature"] != canonical:
            flags.append({"code": "off_modal", "distance": distance})
        if flags:
            deviations.append({**record, "flags": flags, "distance": distance})

    severity_rank = {"high": 0, "review": 1, "info": 2}
    deviations.sort(
        key=lambda item: (
            severity_rank.get(item["severity"], 3),
            -item["distance"],
            item["file"],
            item["line"],
        )
    )

    th_sigs = Counter(c["signature"] for c in columns if c["tag"] == "th")
    td_sigs = Counter(c["signature"] for c in columns if c["tag"] == "td")
    column_canonical = th_sigs.most_common(1)[0][0] if th_sigs else ""

    col_freq: Counter[str] = Counter()
    for column in columns:
        col_freq.update(set(column["classes"]))
    one_off = {token for token, count in col_freq.items() if count == 1}

    column_flags: list[dict] = []
    for column in columns:
        flags: list[dict] = []
        legacy = sorted(
            token
            for token in column["classes"]
            if token.startswith(("sorting", "dataTables_", "column-", "dt-"))
        )
        if legacy:
            flags.append({"code": "legacy_column_token", "tokens": legacy})
        rare = sorted(token for token in column["classes"] if token in one_off)
        if rare:
            flags.append({"code": "one_off_token", "tokens": rare})
        if flags:
            column_flags.append({**column, "flags": flags})

    column_flags.sort(
        key=lambda item: (
            severity_rank.get(item["severity"], 3),
            item["file"],
            item["line"],
        )
    )

    return {
        "files": len(files),
        "tables": len(records),
        "canonical": canonical,
        "canonical_count": canonical_count,
        "core_tokens": core,
        "signatures": [
            {"signature": sig, "count": count}
            for sig, count in signatures.most_common()
        ],
        "deviations": deviations,
        "columns": {
            "cells": len(columns),
            "th_cells": sum(1 for c in columns if c["tag"] == "th"),
            "td_cells": sum(1 for c in columns if c["tag"] == "td"),
            "canonical_th": column_canonical,
            "th_signatures": [
                {"signature": sig, "count": count}
                for sig, count in th_sigs.most_common(12)
            ],
            "td_signatures": [
                {"signature": sig, "count": count}
                for sig, count in td_sigs.most_common(12)
            ],
            "deviations": column_flags,
        },
    }


# ---------------------------------------------------------------------------
# buttons
# ---------------------------------------------------------------------------

A_OPEN = re.compile(r"<a\b", re.I)
BUTTON_OPEN = re.compile(r"<button\b", re.I)
COMPONENT_OPEN = re.compile(r"<x-admin\.button\b", re.I)

BTN_VARIANTS = {
    "primary": "btn-primary",
    "secondary": "btn-secondary",
    "outline-primary": "btn-outline-primary",
    "outline-secondary": "btn-outline-secondary",
    "outline-success": "btn-outline-success",
    "outline-danger": "btn-outline-danger",
    "outline-warning": "btn-outline-warning",
    "outline-info": "btn-outline-info",
    "outline-light": "btn-outline-light",
    "outline-dark": "btn-outline-dark",
    "success": "btn-success",
    "danger": "btn-danger",
    "warning": "btn-warning",
    "info": "btn-info",
    "light": "btn-light",
    "dark": "btn-dark",
    "link": "btn-link",
    "text-primary": "btn-text-primary",
    "text-secondary": "btn-text-secondary",
    "text-danger": "btn-text-danger",
    "text-warning": "btn-text-warning",
    "text-success": "btn-text-success",
    "text-info": "btn-text-info",
    "text-light": "btn-text-light",
    "text-dark": "btn-text-dark",
}
BTN_COLORS = set(BTN_VARIANTS.values()) | {
    "btn-outline-light",
    "btn-label-primary",
    "btn-label-secondary",
    "btn-label-danger",
}
BTN_SIZES = {"sm": "btn-sm", "md": "", "lg": "btn-lg"}
BTN_SHAPES = {"square": "btn-square", "icon": "btn-icon"}
BTN_EFFECTS = {"waves-effect", "waves-light"}
BTN_BASE = {"btn", *BTN_COLORS, *BTN_SIZES.values(), *BTN_SHAPES.values(), *BTN_EFFECTS}
BTN_BASE.discard("")


def is_btn_utility(token: str) -> bool:
    if token in BTN_BASE:
        return True
    if token in {
        "dropdown-toggle",
        "hide-arrow",
        "delete-confirm",
        "change-confirm",
        "disabled",
        "active",
        "btn-group",
        "btn-close",
    }:
        return True
    if re.match(
        r"^(?:w|mw|d|flex|justify|align|text|border|gap|order|float|position|top|bottom|start|end|overflow|m[btsexy]?|p[btsexy]?)-",
        token,
    ):
        return True
    if token.startswith(("bulk-", "individual-", "js-", "btn-label-", "rounded-")):
        return True
    if re.search(
        r"-(confirm|btn|increment|decrement|password|url|toggle|action|trigger|handler|preview|copy|print|download|upload|select|filter|search|export|import|send|sync|refresh|load|apply|reset|remove|add|delete|edit|view|show|hide|open|close|collapse|expand|sort|drag|drop)$",
        token,
    ):
        return True
    return False


def scan_buttons() -> dict:
    files = sorted(VIEWS.rglob("*.blade.php"))
    raw: list[dict] = []
    components: list[dict] = []

    for path in files:
        rel = path.relative_to(ROOT).as_posix()
        src = path.read_text(encoding="utf-8", errors="ignore")

        for tag, pattern in (("a", A_OPEN), ("button", BUTTON_OPEN)):
            for _, offset, attr_text in iter_open_tags(src, pattern):
                a = attrs_of(attr_text)
                tokens = static_tokens(a.get("class", ""))
                if "btn" not in tokens or "btn-close" in tokens:
                    continue
                raw.append(
                    {
                        "file": rel,
                        "line": line_of(src, offset),
                        "tag": tag,
                        "classes": tokens,
                        "signature": " ".join(tokens),
                    }
                )

        for _, offset, attr_text in iter_open_tags(src, COMPONENT_OPEN):
            a = attrs_of(attr_text)
            variant = (a.get("variant") or "primary").strip()
            size = (a.get("size") or "md").strip()
            shape = (a.get("shape") or "").strip()
            ripple = (a.get("ripple") or "").strip().lower() in {"true", "1", "yes"}
            extra = static_tokens(a.get("class", ""))
            dynamic = any("{{" in value or "@" in value for value in (variant, size, shape))
            emitted = ["btn"]
            if variant != "":
                if dynamic:
                    emitted.append("<dynamic-variant>")
                else:
                    emitted.append(BTN_VARIANTS.get(variant, BTN_VARIANTS["primary"]))
            if not dynamic and size in BTN_SIZES and BTN_SIZES[size]:
                emitted.append(BTN_SIZES[size])
            if not dynamic:
                for one in re.split(r"[\s,]+", shape):
                    if one in BTN_SHAPES:
                        emitted.append(BTN_SHAPES[one])
            if ripple:
                emitted.append("waves-effect")
            emitted.extend(extra)
            components.append(
                {
                    "file": rel,
                    "line": line_of(src, offset),
                    "variant": variant,
                    "size": size,
                    "shape": shape,
                    "ripple": ripple,
                    "dynamic": dynamic,
                    "extra": extra,
                    "classes": emitted,
                    "signature": " ".join(emitted),
                }
            )

    raw_sigs = Counter(item["signature"] for item in raw)
    canonical_raw, canonical_raw_count = ("", 0)
    if raw_sigs:
        canonical_raw, canonical_raw_count = raw_sigs.most_common(1)[0]
    canonical_set = set(canonical_raw.split())

    deviations: list[dict] = []
    for item in raw:
        token_set = set(item["classes"])
        colors = sorted(token_set & BTN_COLORS)
        flags: list[dict] = []
        if len(colors) > 1:
            flags.append({"code": "double_color", "tokens": colors})
        if "rounded-pill" in token_set:
            flags.append({"code": "legacy_shape", "tokens": ["rounded-pill"]})
        unknown = sorted(token for token in token_set if not is_btn_utility(token))
        if unknown:
            flags.append({"code": "unknown_token", "tokens": unknown})
        if canonical_set and "btn-square" in canonical_set and "btn-square" not in token_set:
            flags.append({"code": "shape_off_modal", "tokens": ["btn-square"]})
        if flags:
            deviations.append({**item, "flags": flags})

    component_deviations: list[dict] = []
    for item in components:
        flags: list[dict] = []
        if not item["dynamic"]:
            if item["variant"] not in BTN_VARIANTS and item["variant"] != "":
                flags.append({"code": "unknown_variant", "tokens": [item["variant"]]})
            if item["size"] not in BTN_SIZES:
                flags.append({"code": "unknown_size", "tokens": [item["size"]]})
            for one in re.split(r"[\s,]+", item["shape"]):
                if one and one not in BTN_SHAPES:
                    flags.append({"code": "unknown_shape", "tokens": [one]})
        extra_colors = sorted(set(item["extra"]) & BTN_COLORS)
        if extra_colors:
            flags.append({"code": "double_color_in_class", "tokens": extra_colors})
        if "rounded-pill" in item["extra"]:
            flags.append({"code": "legacy_shape", "tokens": ["rounded-pill"]})
        if flags:
            component_deviations.append({**item, "flags": flags})

    return {
        "files": len(files),
        "buttons": len(raw) + len(components),
        "raw_buttons": len(raw),
        "component_buttons": len(components),
        "canonical_raw": canonical_raw,
        "canonical_raw_count": canonical_raw_count,
        "raw_signatures": [
            {"signature": sig, "count": count}
            for sig, count in raw_sigs.most_common(20)
        ],
        "deviations": deviations,
        "component_deviations": component_deviations,
    }


# ---------------------------------------------------------------------------
# routes/web.php
# ---------------------------------------------------------------------------

ROUTE_CALL = re.compile(
    r"\bRoute::(get|post|put|patch|delete|options|any|match|view|redirect|resource|apiResource)\s*\(",
    re.I,
)
GROUP_CALL = re.compile(r"\bRoute::(group|prefix)\s*\(", re.I)

AUTH_NAMES = {
    "login",
    "logout",
    "register",
    "password.request",
    "password.email",
    "password.reset",
    "password.update",
    "password.confirm",
}
TEST_TOKENS = re.compile(
    r"\b(test|testing|debug|dummy|sample|demo|temp|tmp|foo|bar|playground|sandbox|tinker|fake)\b",
    re.I,
)
STATE_GET_URI = re.compile(
    r"(clear|delete|destroy|remove|logout|toggle|flush|purge|rebuild)",
    re.I,
)
STATE_GET_CALL = re.compile(
    r"(Artisan::call|Auth::logout|File::|unlink\(|DB::|->delete\(|->update\(|->save\(|->create\(|->clear\(|->invalidate\(|->regenerate|session\(\)->(?:put|forget|flush|push|pull|increment|decrement|migrate)|request\(\)->session\(\)->(?:put|forget|flush|push|pull|increment|decrement|migrate))",
    re.I,
)


def find_matching(src: str, start: int, open_ch: str = "(", close_ch: str = ")") -> int:
    if start >= len(src) or src[start] != open_ch:
        return -1
    depth = 0
    i = start
    quote: str | None = None
    while i < len(src):
        ch = src[i]
        if quote:
            if ch == "\\":
                i += 2
                continue
            if ch == quote:
                quote = None
            i += 1
            continue
        if ch in "'\"":
            quote = ch
            i += 1
            continue
        if src.startswith("//", i) or ch == "#":
            j = src.find("\n", i)
            i = len(src) if j == -1 else j + 1
            continue
        if src.startswith("/*", i):
            j = src.find("*/", i + 2)
            i = len(src) if j == -1 else j + 2
            continue
        if ch == open_ch:
            depth += 1
        elif ch == close_ch:
            depth -= 1
            if depth == 0:
                return i
        i += 1
    return -1


def split_top(text: str, sep: str = ",") -> list[str]:
    parts: list[str] = []
    depth = 0
    quote: str | None = None
    start = 0
    i = 0
    while i < len(text):
        ch = text[i]
        if quote:
            if ch == "\\":
                i += 2
                continue
            if ch == quote:
                quote = None
            i += 1
            continue
        if ch in "'\"":
            quote = ch
            i += 1
            continue
        if ch in "([{":
            depth += 1
        elif ch in ")]}":
            depth -= 1
        elif ch == sep and depth == 0:
            parts.append(text[start:i].strip())
            start = i + 1
        i += 1
    parts.append(text[start:].strip())
    return [part for part in parts if part]


def first_string(text: str) -> str:
    match = re.match(r"\s*(['\"])(.*?)\1", text, re.S)
    return match.group(2) if match else ""


def group_ranges(src: str) -> list[dict]:
    ranges: list[dict] = []
    for match in GROUP_CALL.finditer(src):
        open_idx = match.end() - 1
        close_idx = find_matching(src, open_idx)
        if close_idx < 0:
            continue
        args = src[open_idx + 1:close_idx]
        prefix = ""
        if match.group(1).lower() == "prefix":
            prefix = first_string(args)
            brace = src.find("{", close_idx + 1)
            if brace == -1:
                continue
        else:
            fm = re.search(r"\bfunction\s*\([^)]*\)\s*(?:use\s*\([^)]*\)\s*)?\{", args)
            if not fm:
                continue
            brace = open_idx + 1 + fm.end() - 1
            pm = re.search(r"['\"]prefix['\"]\s*=>\s*['\"]([^'\"]*)['\"]", args)
            if pm:
                prefix = pm.group(1)
        body_end = find_matching(src, brace, "{", "}")
        if body_end < 0:
            continue
        ranges.append(
            {
                "start": brace,
                "end": body_end,
                "prefix": prefix.strip("/"),
                "args": args,
            }
        )
    return ranges


def parse_routes() -> dict:
    src = ROUTES.read_text(encoding="utf-8", errors="ignore")
    ranges = group_ranges(src)
    routes: list[dict] = []

    for match in ROUTE_CALL.finditer(src):
        method = match.group(1).lower()
        open_idx = match.end() - 1
        close_idx = find_matching(src, open_idx)
        if close_idx < 0:
            continue
        args = src[open_idx + 1:close_idx]

        j = close_idx + 1
        depth = 0
        quote: str | None = None
        while j < len(src):
            ch = src[j]
            if quote:
                if ch == "\\":
                    j += 2
                    continue
                if ch == quote:
                    quote = None
                j += 1
                continue
            if ch in "'\"":
                quote = ch
                j += 1
                continue
            if ch in "([{":
                depth += 1
            elif ch in ")]}":
                depth -= 1
            elif ch == ";" and depth == 0:
                break
            j += 1
        chain = src[close_idx + 1:j]

        parts = split_top(args)
        if method == "match":
            uri = first_string(parts[1]) if len(parts) > 1 else ""
            handler = ", ".join(parts[2:])
        else:
            uri = first_string(parts[0]) if parts else ""
            handler = ", ".join(parts[1:])

        name_match = re.search(r"->name\(\s*(['\"])(.*?)\1", chain, re.S)
        name = name_match.group(2) if name_match else ""
        middleware_match = re.search(r"->middleware\(\s*(.*?)\)\s*(?:->|;|$)", chain, re.S)
        middleware = middleware_match.group(1).strip() if middleware_match else ""

        prefixes = [
            item["prefix"]
            for item in ranges
            if item["start"] <= match.start() <= item["end"] and item["prefix"]
        ]
        prefixes.sort()
        full_uri = "/" + "/".join(prefixes + [uri.strip("/")])
        full_uri = re.sub(r"/+", "/", full_uri)

        is_closure = bool(re.search(r"\b(function|fn)\s*\(", handler))
        handler_lines = handler.count("\n") + 1
        flags: list[dict] = []

        # A closure body is full of variable names; only the URI, route name and
        # controller method are identities worth matching for test/debug tokens.
        action_text = "" if is_closure else handler
        haystack = f"{uri} {name} {action_text}"
        test_hit = TEST_TOKENS.search(haystack)
        if test_hit:
            flags.append(
                {
                    "code": "test_debug_endpoint",
                    "severity": "review",
                    "reason": f"token '{test_hit.group(1)}' in uri/name/handler",
                }
            )
        if re.search(r"\bpreview\b", haystack, re.I):
            flags.append(
                {
                    "code": "preview_endpoint",
                    "severity": "info",
                    "reason": "preview route; confirm it is not a production entry point",
                }
            )
        if is_closure and re.search(
            r"^\s*(?:function\s*\([^)]*\)\s*\{?\s*return\s+view\(|fn\s*\([^)]*\)\s*=>\s*view\()",
            handler,
            re.S,
        ):
            flags.append(
                {
                    "code": "view_only_closure",
                    "severity": "review",
                    "reason": "presentation closure in routes/web.php",
                }
            )
        if re.search(r"\b(dd|dump|var_dump|print_r|ray)\s*\(", handler):
            flags.append(
                {
                    "code": "debug_call",
                    "severity": "high",
                    "reason": "debug output left in the handler",
                }
            )
        if method == "get" and (
            STATE_GET_URI.search(uri) or STATE_GET_CALL.search(handler)
        ):
            flags.append(
                {
                    "code": "state_changing_get",
                    "severity": "review",
                    "reason": "GET route appears to mutate session, files or data",
                }
            )
        if method == "any":
            flags.append(
                {
                    "code": "catch_all_method",
                    "severity": "review",
                    "reason": "Route::any accepts every verb",
                }
            )
        if is_closure and handler_lines >= 15:
            flags.append(
                {
                    "code": "business_logic_in_route",
                    "severity": "review",
                    "reason": f"closure handler is {handler_lines} lines",
                }
            )
        if name in AUTH_NAMES and "Auth::routes(" in src:
            flags.append(
                {
                    "code": "framework_name_collision",
                    "severity": "high",
                    "reason": "Auth::routes() already registers this name",
                }
            )

        routes.append(
            {
                "line": line_of(src, match.start()),
                "method": method,
                "uri": uri,
                "full_uri": full_uri,
                "name": name,
                "handler": re.sub(r"\s+", " ", handler)[:220],
                "middleware": middleware[:160],
                "closure": is_closure,
                "handler_lines": handler_lines,
                "flags": flags,
            }
        )

    by_name: dict[str, list[dict]] = defaultdict(list)
    by_uri: dict[tuple[str, str], list[dict]] = defaultdict(list)
    for route in routes:
        if route["name"]:
            by_name[route["name"]].append(route)
        by_uri[(route["method"], route["full_uri"])].append(route)

    for name, group in by_name.items():
        if len(group) > 1:
            for route in group:
                route["flags"].append(
                    {
                        "code": "duplicate_name",
                        "severity": "high",
                        "reason": f"name '{name}' is declared {len(group)} times at lines "
                        + ", ".join(str(item["line"]) for item in group),
                    }
                )
    for (method, uri), group in by_uri.items():
        if len(group) > 1:
            for route in group:
                route["flags"].append(
                    {
                        "code": "duplicate_uri",
                        "severity": "high",
                        "reason": f"{method.upper()} {uri} is declared {len(group)} times at lines "
                        + ", ".join(str(item["line"]) for item in group),
                    }
                )

    findings = [route for route in routes if route["flags"]]
    findings.sort(key=lambda route: route["line"])
    code_counts = Counter(
        flag["code"] for route in findings for flag in route["flags"]
    )

    auth_line = line_of(src, src.find("Auth::routes(")) if "Auth::routes(" in src else None
    return {
        "file": ROUTES.relative_to(ROOT).as_posix(),
        "lines": src.count("\n") + 1,
        "parsed": len(routes),
        "named": sum(1 for route in routes if route["name"]),
        "closures": sum(1 for route in routes if route["closure"]),
        "findings": findings,
        "flag_counts": dict(code_counts.most_common()),
        "auth_routes_line": auth_line,
        "duplicate_names": [
            {"name": name, "lines": [route["line"] for route in group]}
            for name, group in by_name.items()
            if len(group) > 1
        ],
        "duplicate_uris": [
            {"method": method, "uri": uri, "lines": [route["line"] for route in group]}
            for (method, uri), group in by_uri.items()
            if len(group) > 1
        ],
    }


# ---------------------------------------------------------------------------
# public assets
# ---------------------------------------------------------------------------

ASSET_EXTS = {
    ".css",
    ".js",
    ".mjs",
    ".map",
    ".png",
    ".jpg",
    ".jpeg",
    ".gif",
    ".svg",
    ".webp",
    ".ico",
    ".woff",
    ".woff2",
    ".ttf",
    ".eot",
    ".otf",
    ".json",
    ".html",
    ".pdf",
    ".mp3",
    ".mp4",
    ".webm",
    ".zip",
}
PROTECTED_ROOT_FILES = {"index.php", ".htaccess", "robots.txt", "favicon.ico"}
PROTECTED_DIRS = ("uploads/", "storage/")
# Only a path whose owner is the codebase, not the database or a seeder, can be
# called safe from static references alone.
SAFE_PREFIXES = (
    "admin/assets/css/",
    "admin/assets/js/",
    "admin/assets/img/",
    "assets/global/",
    "assets/font/",
    "assets/css/",
    "assets/js/",
    "frontend/css/",
    "frontend/js/",
)
REVIEW_PREFIXES = (
    "admin/assets/vendor/",
    "assets/images/",
    "frontend/landing/",
    "branding/",
    "img/",
    "seed-assets/",
)
CORPUS_DIRS = ("app", "resources", "routes", "config", "database", "bootstrap", "tests")
CORPUS_ROOT_FILES = ("composer.json", "package.json", ".env.example")
CORPUS_EXTS = {
    ".php",
    ".js",
    ".mjs",
    ".css",
    ".json",
    ".xml",
    ".yml",
    ".yaml",
    ".blade.php",
}
QUOTED = re.compile(r"""(["'])([^"'\n]{2,300})\1""")
URL_CALL = re.compile(r"url\(\s*(['\"]?)([^)'\"]+)\1\s*\)", re.I)


def norm_ref(value: str) -> str:
    value = value.strip().replace("\\", "/")
    value = value.split("#", 1)[0].split("?", 1)[0]
    value = re.sub(r"^\./", "", value)
    value = posixpath.normpath(value)
    if value == ".":
        return ""
    return value.lstrip("/")


def read_text(path: Path, limit: int = 2_000_000) -> str:
    try:
        if path.stat().st_size > limit:
            return ""
        return path.read_text(encoding="utf-8", errors="ignore")
    except OSError:
        return ""


def corpus_files() -> list[Path]:
    files: list[Path] = []
    for directory in CORPUS_DIRS:
        base = ROOT / directory
        if not base.exists():
            continue
        for path in base.rglob("*"):
            if not path.is_file():
                continue
            if any(part in {".git", "node_modules", "vendor", "storage"} for part in path.parts):
                continue
            name = path.name
            if name.endswith(".blade.php") or path.suffix in CORPUS_EXTS:
                files.append(path)
    for name in CORPUS_ROOT_FILES:
        path = ROOT / name
        if path.is_file():
            files.append(path)
    return files


def scan_assets() -> dict:
    public_files: dict[str, Path] = {}
    for path in PUBLIC.rglob("*"):
        if not path.is_file() or path.is_symlink():
            continue
        rel = path.relative_to(PUBLIC).as_posix()
        if "/.zombiecoder/" in f"/{rel}/":
            continue
        public_files[rel] = path

    refs: set[str] = set()
    refs_by_source: dict[str, set[str]] = {}
    corpus_text: dict[str, str] = {}
    for path in corpus_files():
        text = read_text(path)
        if not text:
            continue
        rel = path.relative_to(ROOT).as_posix()
        corpus_text[rel] = text
        found: set[str] = set()
        for _, value in QUOTED.findall(text):
            found.add(norm_ref(value))
        for _, value in URL_CALL.findall(text):
            found.add(norm_ref(value))
        refs.update(found)
        refs_by_source[rel] = found

    def referenced_by_corpus(rel: str) -> bool:
        if rel in refs or f"/{rel}" in refs:
            return True
        return any(value.endswith("/" + rel) for value in refs)

    live: set[str] = set()
    for rel in public_files:
        if rel in PROTECTED_ROOT_FILES or rel.startswith(PROTECTED_DIRS):
            live.add(rel)
            continue
        if referenced_by_corpus(rel):
            live.add(rel)

    # Iterative pruning: an asset referenced by a live public asset is live too.
    changed = True
    while changed:
        changed = False
        for rel in sorted(live):
            if rel not in public_files:
                continue
            if public_files[rel].suffix.lower() not in {".css", ".js", ".mjs", ".html", ".svg"}:
                continue
            text = read_text(public_files[rel])
            if not text:
                continue
            base = Path(rel).parent
            candidates: set[str] = set()
            for _, value in QUOTED.findall(text):
                candidates.add(value)
            for _, value in URL_CALL.findall(text):
                candidates.add(value)
            for value in candidates:
                value = value.strip()
                if not value or value.startswith(("http://", "https://", "//", "data:", "#")):
                    continue
                if value.startswith("/"):
                    target = norm_ref(value)
                else:
                    target = norm_ref((base / value).as_posix())
                target = re.sub(r"/+", "/", target)
                if target in public_files and target not in live:
                    live.add(target)
                    changed = True

    unused = [rel for rel in public_files if rel not in live]
    safe: list[dict] = []
    review: list[dict] = []
    for rel in sorted(unused):
        path = public_files[rel]
        size = path.stat().st_size
        item = {
            "path": rel,
            "bytes": size,
            "ext": path.suffix.lower(),
        }
        protected = rel.startswith(PROTECTED_DIRS) or rel in PROTECTED_ROOT_FILES
        review_dir = rel.startswith(REVIEW_PREFIXES)
        safe_dir = rel.startswith(SAFE_PREFIXES)
        dynamic = False
        stem = Path(rel).stem
        for text in corpus_text.values():
            if f"{stem}" in text and re.search(
                r"(asset\(|mix\(|vite\(|\+\s*['\"]|['\"]\s*\+|\.\s*['\"])", text
            ):
                dynamic = True
                break
        if protected:
            item["reason"] = "protected runtime directory"
            review.append(item)
        elif review_dir:
            item["reason"] = "database/seeder/vendor-owned path; static references alone cannot prove it is dead"
            review.append(item)
        elif dynamic:
            item["reason"] = "possible dynamic reference (concatenated asset path)"
            review.append(item)
        elif not safe_dir:
            item["reason"] = "outside the code-owned asset prefixes; review before deleting"
            review.append(item)
        elif item["ext"] not in ASSET_EXTS:
            item["reason"] = "not a recognised asset extension"
            review.append(item)
        else:
            item["reason"] = "no static reference in app, routes, views, config, database or tests"
            safe.append(item)

    safe.sort(key=lambda item: -item["bytes"])
    review.sort(key=lambda item: -item["bytes"])
    return {
        "public_files": len(public_files),
        "corpus_files": len(corpus_text),
        "referenced": len(live),
        "unused": len(unused),
        "safe_to_delete": safe,
        "safe_bytes": sum(item["bytes"] for item in safe),
        "needs_review": review,
        "review_bytes": sum(item["bytes"] for item in review),
        "top_unused": (safe + review)[:40],
    }


# ---------------------------------------------------------------------------
# report
# ---------------------------------------------------------------------------

def build_report(sections: set[str]) -> dict:
    report: dict = {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "root": str(ROOT),
        "sections": sorted(sections),
    }
    if "tables" in sections:
        report["tables"] = scan_tables()
    if "buttons" in sections:
        report["buttons"] = scan_buttons()
    if "routes" in sections:
        report["routes"] = parse_routes()
    if "assets" in sections:
        report["assets"] = scan_assets()
    return report


def md_table(rows: list[list[str]], headers: list[str]) -> str:
    out = ["| " + " | ".join(headers) + " |", "| " + " | ".join("---" for _ in headers) + " |"]
    for row in rows:
        out.append("| " + " | ".join(str(cell).replace("|", "\\|") for cell in row) + " |")
    return "\n".join(out)


def write_markdown(report: dict, path: Path) -> None:
    lines: list[str] = []
    lines.append("# Admin UI, route and public asset audit")
    lines.append("")
    lines.append(f"Generated: `{report['generated_at']}`")
    lines.append(f"Root: `{report['root']}`")
    lines.append("")

    tables = report.get("tables")
    if tables:
        lines.append("## Tables")
        lines.append("")
        lines.append(
            f"Scanned {tables['files']} Blade files, {tables['tables']} tables. "
            f"Modal signature `{tables['canonical']}` ({tables['canonical_count']} uses)."
        )
        lines.append("")
        lines.append("Core tokens: " + ", ".join(f"`{token}`" for token in tables["core_tokens"]))
        lines.append("")
        sig_rows = [
            [f"`{item['signature'] or '(no class)'}`", item["count"]]
            for item in tables["signatures"][:10]
        ]
        lines.append(md_table(sig_rows, ["Table signature", "Uses"]))
        lines.append("")
        rows = []
        for item in tables["deviations"][:60]:
            reasons = "; ".join(
                f"{flag['code']}: {', '.join(flag.get('tokens', []))}"
                for flag in item["flags"]
            )
            rows.append(
                [
                    f"`{item['file']}:{item['line']}`",
                    f"{item['context']} ({item['severity']})",
                    f"`{item['signature'] or '(no class)'}`",
                    reasons,
                ]
            )
        lines.append(md_table(rows, ["File", "Context", "Signature", "Why it differs"]))
        lines.append("")
        columns = tables["columns"]
        lines.append(
            f"Column cells: {columns['cells']} "
            f"({columns['th_cells']} th, {columns['td_cells']} td). "
            f"Modal th signature `{columns['canonical_th'] or '(none)'}`."
        )
        lines.append("")
        th_rows = [
            [f"`{item['signature']}`", item["count"]]
            for item in columns["th_signatures"][:8]
        ]
        lines.append("Most common th signatures:")
        lines.append("")
        lines.append(md_table(th_rows, ["th signature", "Uses"]))
        lines.append("")
        td_rows = [
            [f"`{item['signature']}`", item["count"]]
            for item in columns["td_signatures"][:8]
        ]
        lines.append("Most common td signatures:")
        lines.append("")
        lines.append(md_table(td_rows, ["td signature", "Uses"]))
        lines.append("")
        col_rows = []
        for item in columns["deviations"][:40]:
            reasons = "; ".join(
                f"{flag['code']}: {', '.join(flag.get('tokens', []))}"
                for flag in item["flags"]
            )
            col_rows.append(
                [
                    f"`{item['file']}:{item['line']}`",
                    item["tag"],
                    f"{item['context']} ({item['severity']})",
                    f"`{item['signature']}`",
                    reasons,
                ]
            )
        lines.append(md_table(col_rows, ["File", "Cell", "Context", "Signature", "Why it differs"]))
        lines.append("")

    buttons = report.get("buttons")
    if buttons:
        lines.append("## Buttons")
        lines.append("")
        lines.append(
            f"Scanned {buttons['files']} Blade files, {buttons['buttons']} buttons "
            f"({buttons['raw_buttons']} raw, {buttons['component_buttons']} component). "
            f"Modal raw signature `{buttons['canonical_raw']}` ({buttons['canonical_raw_count']} uses)."
        )
        lines.append("")
        rows = []
        for item in buttons["deviations"][:60]:
            reasons = "; ".join(
                f"{flag['code']}: {', '.join(flag.get('tokens', []))}"
                for flag in item["flags"]
            )
            rows.append(
                [
                    f"`{item['file']}:{item['line']}`",
                    f"`{item['signature']}`",
                    reasons,
                ]
            )
        for item in buttons["component_deviations"][:40]:
            reasons = "; ".join(
                f"{flag['code']}: {', '.join(flag.get('tokens', []))}"
                for flag in item["flags"]
            )
            rows.append(
                [
                    f"`{item['file']}:{item['line']}`",
                    f"`{item['signature']}`",
                    reasons,
                ]
            )
        lines.append(md_table(rows, ["File", "Signature", "Why it differs"]))
        lines.append("")

    routes = report.get("routes")
    if routes:
        lines.append("## routes/web.php")
        lines.append("")
        lines.append(
            f"{routes['lines']} lines, {routes['parsed']} parsed routes "
            f"({routes['named']} named, {routes['closures']} closures), "
            f"{len(routes['findings'])} findings."
        )
        if routes["auth_routes_line"]:
            lines.append(
                f"`Auth::routes()` at line {routes['auth_routes_line']} registers login/logout/register/password names."
            )
        lines.append("")
        rows = []
        for item in routes["findings"][:80]:
            reasons = "; ".join(
                f"{flag['code']}: {flag['reason']}" for flag in item["flags"]
            )
            rows.append(
                [
                    item["line"],
                    item["method"].upper(),
                    f"`{item['full_uri']}`",
                    f"`{item['name']}`" if item["name"] else "",
                    reasons,
                ]
            )
        lines.append(md_table(rows, ["Line", "Verb", "URI", "Name", "Why it is flagged"]))
        lines.append("")

    assets = report.get("assets")
    if assets:
        lines.append("## Public assets")
        lines.append("")
        lines.append(
            f"{assets['public_files']} files under `public/`, "
            f"{assets['referenced']} referenced by live code, {assets['unused']} unused. "
            f"Safe-to-delete: {len(assets['safe_to_delete'])} files, "
            f"{assets['safe_bytes']} bytes. Needs review: {len(assets['needs_review'])} files."
        )
        lines.append("")
        lines.append(
            "Static references only: `uploads/`, `storage/`, `seed-assets/`, "
            "`branding/`, `img/`, `assets/images/`, `frontend/landing/` and "
            "`admin/assets/vendor/` stay in needs-review because a database row, "
            "seeder or vendor loader can own them."
        )
        lines.append("")
        rows = [
            [f"`{item['path']}`", item["bytes"], item["reason"]]
            for item in assets["safe_to_delete"][:80]
        ]
        lines.append(md_table(rows, ["Path", "Bytes", "Reason"]))
        lines.append("")

    path.write_text("\n".join(lines) + "\n", encoding="utf-8")


def section_marker(name: str, report: dict) -> str:
    if name == "tables":
        data = report["tables"]
        return (
            f"TABLES_OK files={data['files']} tables={data['tables']} "
            f"deviations={len(data['deviations'])} columns={data['columns']['cells']} "
            f"column_deviations={len(data['columns']['deviations'])}"
        )
    if name == "buttons":
        data = report["buttons"]
        return (
            f"BUTTONS_OK buttons={data['buttons']} signatures={len(data['raw_signatures'])} "
            f"deviations={len(data['deviations'])} component_deviations={len(data['component_deviations'])}"
        )
    if name == "routes":
        data = report["routes"]
        return (
            f"ROUTES_OK parsed={data['parsed']} findings={len(data['findings'])} "
            f"duplicate_names={len(data['duplicate_names'])} duplicate_uris={len(data['duplicate_uris'])}"
        )
    if name == "assets":
        data = report["assets"]
        return (
            f"ASSETS_OK scanned={data['public_files']} referenced={data['referenced']} "
            f"unused={data['unused']} safe={len(data['safe_to_delete'])} review={len(data['needs_review'])}"
        )
    raise ValueError(name)


def verify(report: dict, json_path: Path) -> list[str]:
    errors: list[str] = []
    tables = report.get("tables", {})
    buttons = report.get("buttons", {})
    routes = report.get("routes", {})
    assets = report.get("assets", {})

    if tables.get("files", 0) < 20:
        errors.append("too few admin Blade files scanned")
    if tables.get("tables", 0) < 20:
        errors.append("too few tables found")
    if not tables.get("canonical"):
        errors.append("no canonical table signature")
    if buttons.get("buttons", 0) < 50:
        errors.append("too few buttons found")
    if not buttons.get("canonical_raw"):
        errors.append("no canonical button signature")
    if routes.get("parsed", 0) < 100:
        errors.append("too few routes parsed")
    if not routes.get("findings"):
        errors.append("no route findings")
    if assets.get("public_files", 0) < 100:
        errors.append("too few public files scanned")
    if not json_path.is_file():
        errors.append("JSON report was not written")
    else:
        try:
            loaded = json.loads(json_path.read_text(encoding="utf-8"))
            for key in ("tables", "buttons", "routes", "assets"):
                if key not in loaded:
                    errors.append(f"JSON report missing section {key}")
        except json.JSONDecodeError as exc:
            errors.append(f"JSON report is not valid JSON: {exc}")
    return errors


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="admin UI, route and public asset audit"
    )
    parser.add_argument(
        "--section",
        choices=["all", "tables", "columns", "buttons", "routes", "assets"],
        default="all",
        help="run one section instead of all four",
    )
    parser.add_argument("--json", type=Path, default=DEFAULT_JSON)
    parser.add_argument("--md", type=Path, default=DEFAULT_MD)
    parser.add_argument("--no-report", action="store_true", help="print only, write nothing")
    parser.add_argument(
        "--verify",
        action="store_true",
        help="run every section, write the report and assert the evidence",
    )
    parser.add_argument("--limit", type=int, default=40, help="rows in the terminal summary")
    args = parser.parse_args(argv)

    section = args.section
    if section == "columns":
        section = "tables"
    sections = {"tables", "buttons", "routes", "assets"} if section == "all" else {section}

    report = build_report(sections)

    if not args.no_report:
        args.json.parent.mkdir(parents=True, exist_ok=True)
        args.json.write_text(
            json.dumps(report, indent=2, ensure_ascii=False), encoding="utf-8"
        )
        write_markdown(report, args.md)

    if "tables" in report:
        print(section_marker("tables", report))
        data = report["tables"]
        print(f"  canonical table: {data['canonical'] or '(none)'}")
        for item in data["deviations"][: args.limit]:
            reasons = "; ".join(
                f"{flag['code']}={','.join(flag.get('tokens', [])) or flag.get('distance', '')}"
                for flag in item["flags"]
            )
            print(
                f"  {item['file']}:{item['line']}  [{item['signature'] or '(no class)'}]"
                f"  {item['context']}/{item['severity']}  {reasons}"
            )
        print(f"  column cells: {data['columns']['cells']}  deviations: {len(data['columns']['deviations'])}")
        for item in data["columns"]["deviations"][: min(args.limit, 15)]:
            reasons = "; ".join(
                f"{flag['code']}={','.join(flag.get('tokens', []))}"
                for flag in item["flags"]
            )
            print(
                f"  {item['file']}:{item['line']}  <{item['tag']}> [{item['signature']}]"
                f"  {item['context']}/{item['severity']}  {reasons}"
            )

    if "buttons" in report:
        print(section_marker("buttons", report))
        data = report["buttons"]
        print(f"  canonical raw: {data['canonical_raw'] or '(none)'}")
        for item in data["deviations"][: args.limit]:
            reasons = "; ".join(
                f"{flag['code']}={','.join(flag.get('tokens', []))}"
                for flag in item["flags"]
            )
            print(f"  {item['file']}:{item['line']}  [{item['signature']}]  {reasons}")
        for item in data["component_deviations"][: min(args.limit, 15)]:
            reasons = "; ".join(
                f"{flag['code']}={','.join(flag.get('tokens', []))}"
                for flag in item["flags"]
            )
            print(f"  {item['file']}:{item['line']}  <x-admin.button> [{item['signature']}]  {reasons}")

    if "routes" in report:
        print(section_marker("routes", report))
        data = report["routes"]
        for item in data["findings"][: args.limit]:
            reasons = "; ".join(
                f"{flag['code']}: {flag['reason']}" for flag in item["flags"]
            )
            print(
                f"  line {item['line']}  {item['method'].upper()} {item['full_uri']}"
                f"  name={item['name'] or '(none)'}  {reasons}"
            )

    if "assets" in report:
        print(section_marker("assets", report))
        data = report["assets"]
        print(
            f"  safe-to-delete bytes: {data['safe_bytes']}  "
            f"needs-review files: {len(data['needs_review'])}"
        )
        for item in data["safe_to_delete"][: args.limit]:
            print(f"  {item['path']}  {item['bytes']} bytes  {item['reason']}")

    if args.verify:
        errors = verify(report, args.json)
        if errors:
            for error in errors:
                print(f"AUDIT_FAILED {error}", file=sys.stderr)
            return 1
        print("AUDIT_VERIFIED sections=tables,columns,buttons,routes,assets")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
