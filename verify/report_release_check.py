#!/usr/bin/env python3
"""Read the artifacts a release check needs and print REPORT_RELEASE_OK.

The daily-report message is captured by a local SMTP sink (the same protocol
Laravel uses in production); the three spreadsheets are downloaded from the
admin export routes. This script opens the message and every workbook with a
real parser, so an unreadable file or a wrong total fails the check instead of
being reported as untested.

    python3 verify/report_release_check.py [--total 6110] [--mail /tmp/report-mail.eml]
"""
import argparse
import os
import sys

try:
    import openpyxl
except ImportError:
    sys.exit('openpyxl is required: pip install openpyxl')


def total_row(worksheet, column):
    for row in worksheet.iter_rows(values_only=True):
        if row[0] == 'TOTAL':
            return row[column]
    return None


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--total', type=float, default=6110.0)
    parser.add_argument('--mail', default='/tmp/report-mail.eml')
    parser.add_argument('--order-line', default='/tmp/report-order.xlsx')
    parser.add_argument('--order-grain', default='/tmp/report-order-grain.xlsx')
    parser.add_argument('--stock', default='/tmp/report-stock.xlsx')
    args = parser.parse_args()

    failures = []

    mail = args.mail
    if not os.path.exists(mail):
        failures.append('no captured message at ' + mail)
    else:
        raw = open(mail, 'rb').read().decode('utf-8', 'replace')
        if '\nTo: owner@zevo.test' not in '\n' + raw:
            failures.append('message has no To: owner@zevo.test header')
        if 'Subject: Daily report' not in raw:
            failures.append('message has no daily-report subject')
        formatted = '{:,.0f}'.format(args.total)
        if formatted not in raw:
            failures.append('message body does not carry ' + formatted)

    line = openpyxl.load_workbook(args.order_line).active
    grain = openpyxl.load_workbook(args.order_grain).active
    stock = openpyxl.load_workbook(args.stock).active

    # column indexes: line sheet Sale=5 Qty=6; grain Total=8 Shipping=7 Lines=3; stock Revenue=6 COGS=7
    line_sale = total_row(line, 5)
    line_qty = total_row(line, 6)
    grain_total = total_row(grain, 8)
    grain_shipping = total_row(grain, 7)
    grain_qty = total_row(grain, 4)
    stock_revenue = total_row(stock, 6)
    stock_cogs = total_row(stock, 7)

    checks = [
        ('line sheet total', line_sale, args.total - (grain_shipping or 0)),
        ('grain sheet total', grain_total, args.total),
        ('stock revenue', stock_revenue, line_sale),
        ('line qty', line_qty, grain_qty),
    ]
    for name, got, want in checks:
        if got is None or want is None or abs(float(got) - float(want)) > 0.01:
            failures.append('%s: got %r want %r' % (name, got, want))

    if not stock_cogs or float(stock_cogs) <= 0:
        failures.append('stock sheet carries no COGS')

    product_rows = sum(1 for row in stock.iter_rows(min_row=2, values_only=True) if isinstance(row[0], int))
    if product_rows < 1:
        failures.append('stock sheet lists no product')

    if failures:
        for failure in failures:
            print('FAIL ' + failure, file=sys.stderr)
        print('REPORT_RELEASE_CHECK_FAILED', file=sys.stderr)
        return 1

    print('REPORT_RELEASE_OK mail=%d bytes subject="Daily report" total=%.2f grain=%.2f shipping=%.2f line_sale=%.2f products=%d stock_cogs=%.2f'
          % (len(raw), float(grain_total), float(grain_total), float(grain_shipping), float(line_sale), product_rows, float(stock_cogs)))
    return 0


if __name__ == '__main__':
    sys.exit(main())