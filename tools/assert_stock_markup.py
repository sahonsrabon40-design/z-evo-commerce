#!/usr/bin/env python3
"""
Assert the out-of-stock contract on captured storefront HTML.

The verifier captures six pages in two states:

    instock_<page>.html   product has sellable stock
    zero_<page>.html      the same product's variant stock was zeroed

and this script proves the two states differ in exactly the required way:

  * in stock  -> the card/detail page offers an active order action
  * zero stock-> the page says "out of stock" and no active order action exists

Pages: classic_home, classic_cat, classic_details,
       modern_home,  modern_cat,  modern_details

Usage:
    python3 tools/assert_stock_markup.py --dir work/tmp/stock-pages \
        --product-id 1 --prefix instock
    python3 tools/assert_stock_markup.py --dir work/tmp/stock-pages \
        --product-id 1 --prefix zero

Exit 0 prints ASSERT_OK; any violation prints ASSERT_FAIL and exits 1.
"""

import argparse
import re
import sys
from pathlib import Path

FAILURES = []
CHECKS = 0


def fail(message: str) -> None:
    FAILURES.append(message)


def check(condition: bool, message: str) -> None:
    global CHECKS
    CHECKS += 1
    if not condition:
        fail(message)


def strip_scripts(html: str) -> str:
    html = re.sub(r"(?is)<script\b.*?</script>", "", html)
    html = re.sub(r"(?is)<style\b.*?</style>", "", html)
    return html


def read(path: Path) -> str:
    if not path.is_file():
        fail(f"missing capture: {path}")
        return ""
    return path.read_text(encoding="utf-8", errors="ignore")


def card_blocks(html: str, product_id: int, kind: str) -> list[str]:
    marker = f'data-product-id="{product_id}"'
    blocks = []
    for match in re.finditer(re.escape(marker), html):
        index = match.start()
        if kind == "classic":
            start = html.rfind('<div class="product-card', 0, index)
            next_start = html.find('<div class="product-card', index + len(marker))
        else:
            start = html.rfind("<article", 0, index)
            next_start = html.find("<article", index + len(marker))
        if start < 0:
            start = max(0, index - 400)
        end = next_start if next_start > 0 else min(len(html), index + 8000)
        blocks.append(html[start:end])
    return blocks


def assert_listing(page: str, html: str, product_id: int, kind: str, prefix: str) -> None:
    dom = strip_scripts(html)
    blocks = card_blocks(dom, product_id, kind)
    check(len(blocks) >= 1, f"{page}: product {product_id} card not found")

    for number, block in enumerate(blocks, 1):
        label = f"{page} card {number}"

        if prefix == "instock":
            if kind == "classic":
                check('data-in-stock="1"' in block, f"{label}: expected data-in-stock=1")
                check(
                    "add-to-cart-btn" in block,
                    f"{label}: expected an active order action",
                )
                check(
                    "disabled" not in block,
                    f"{label}: in-stock card must not render a disabled order action",
                )
                check(
                    "product-stock-badge" not in block,
                    f"{label}: in-stock card must not carry the out-of-stock badge",
                )
            else:
                check("data-add-to-cart" in block, f"{label}: expected a cart form")
                check(
                    f'name="id" value="{product_id}"' in block,
                    f"{label}: cart form must carry the product id",
                )
                check(
                    "fm-product-soldout" not in block and "fm-pill--out" not in block,
                    f"{label}: in-stock card must not carry the sold-out plate",
                )
        else:
            if kind == "classic":
                check('data-in-stock="0"' in block, f"{label}: expected data-in-stock=0")
                check(
                    "product-stock-badge" in block,
                    f"{label}: expected the out-of-stock badge",
                )
                check(
                    "addToCart" not in block,
                    f"{label}: sold-out card must not render an active addToCart",
                )
                check(
                    "product-card-order-now" not in block,
                    f"{label}: sold-out card must not render the Buy Now link",
                )
                check(
                    re.search(r"add-to-cart-btn[^>]*disabled", block) is not None,
                    f"{label}: expected a disabled order action",
                )
            else:
                check(
                    "fm-product-soldout" in block or "fm-pill--out" in block,
                    f"{label}: expected the sold-out plate",
                )
                check(
                    re.search(r"out of stock", block, re.I) is not None,
                    f"{label}: expected visible out-of-stock wording",
                )
                check(
                    "data-add-to-cart" not in block,
                    f"{label}: sold-out card must not render a cart form",
                )
                check(
                    "cart/store" not in block,
                    f"{label}: sold-out card must not post to the cart",
                )
                check(
                    "fm-btn-cart-secondary" not in block,
                    f"{label}: sold-out card must not render the add-to-cart button",
                )


def assert_details(page: str, html: str, product_id: int, kind: str, prefix: str) -> None:
    dom = strip_scripts(html)

    if prefix == "instock":
        if kind == "classic":
            check(
                "product-add-to-cart" in dom,
                f"{page}: in-stock details must render the quantity/add-to-cart block",
            )
            check(
                "product-buy-now-form" in dom,
                f"{page}: in-stock details must render the buy-now form",
            )
        else:
            check("data-fm-cta" in dom, f"{page}: in-stock details must render the FM CTAs")
            check(
                'id="fmDetailActions"' in dom,
                f"{page}: in-stock details must render the FM action row",
            )
    else:
        if kind == "classic":
            check(
                "product-add-to-cart" not in dom,
                f"{page}: sold-out details must hide the add-to-cart block",
            )
            check(
                "product-buy-now-form" not in dom,
                f"{page}: sold-out details must hide the buy-now form",
            )
            check(
                re.search(r"alert alert-warning[^>]*>\s*Out of stock", dom, re.I) is not None,
                f"{page}: sold-out details must show the classic out-of-stock notice",
            )
        else:
            check(
                "data-fm-cta" not in dom,
                f"{page}: sold-out details must hide every FM CTA",
            )
            check(
                'id="fmDetailActions"' not in dom,
                f"{page}: sold-out details must hide the FM action row",
            )
            check(
                "This product is out of stock" in dom,
                f"{page}: sold-out details must show the FM out-of-stock notice",
            )


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--dir", required=True)
    parser.add_argument("--product-id", required=True, type=int)
    parser.add_argument("--prefix", required=True, choices=["instock", "zero"])
    parser.add_argument("--theme", choices=["all", "classic", "modern"], default="all")
    args = parser.parse_args()

    directory = Path(args.dir)
    want_classic = args.theme in ("all", "classic")
    want_modern = args.theme in ("all", "modern")

    if want_classic:
        classic_home = read(directory / f"{args.prefix}_classic_home.html")
        classic_cat = read(directory / f"{args.prefix}_classic_cat.html")
        classic_details = read(directory / f"{args.prefix}_classic_details.html")

        assert_listing("classic_home", classic_home, args.product_id, "classic", args.prefix)
        assert_listing("classic_cat", classic_cat, args.product_id, "classic", args.prefix)
        assert_details("classic_details", classic_details, args.product_id, "classic", args.prefix)

    if want_modern:
        modern_home = read(directory / f"{args.prefix}_modern_home.html")
        modern_cat = read(directory / f"{args.prefix}_modern_cat.html")
        modern_details = read(directory / f"{args.prefix}_modern_details.html")

        assert_listing("modern_home", modern_home, args.product_id, "modern", args.prefix)
        assert_listing("modern_cat", modern_cat, args.product_id, "modern", args.prefix)
        assert_details("modern_details", modern_details, args.product_id, "modern", args.prefix)

    if FAILURES:
        print(f"ASSERT_FAIL prefix={args.prefix} theme={args.theme} checks={CHECKS} failures={len(FAILURES)}")
        for failure in FAILURES:
            print(f"  - {failure}")
        return 1

    print(f"ASSERT_OK prefix={args.prefix} theme={args.theme} checks={CHECKS}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
