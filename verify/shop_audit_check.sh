#!/usr/bin/env bash
#
# Verifies the ShopWorkflowAuditTest storefront contract.
#
# The test pins frontend_theme=modern in setUp because the live database can be
# switched to classic by an admin. This script runs the whole file and prints
# ZC_SHOP_AUDIT_OK only when all nine tests pass with no failures.
#
# Usage: bash verify/shop_audit_check.sh
set -u

cd "$(dirname "$0")/.." || exit 1

output=$(php artisan test tests/Feature/ShopWorkflowAuditTest.php 2>&1)
status=$?

printf '%s\n' "$output" | grep -E "^  Tests:" || true

if [ "$status" -eq 0 ] && printf '%s\n' "$output" | grep -qE "Tests:[[:space:]]+9 passed"; then
    echo ZC_SHOP_AUDIT_OK
    exit 0
fi

echo ZC_SHOP_AUDIT_FAIL
exit 1
