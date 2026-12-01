#!/usr/bin/env python3
"""Convert JSONL export output to RFC 4180 CSV.

Reads one JSON object per line (as produced by tools/export-*.sql, which emit
a single JSON_OBJECT per row) and writes CSV with QUOTE_MINIMAL.

Usage:
    mysql ... < tools/export-question-regex.sql | python3 tools/qa/jsonl_to_csv.py > export.csv
    python3 tools/qa/jsonl_to_csv.py export.jsonl -o export.csv --columns project_ref,regex
"""

import argparse
import csv
import json
import sys


def parse_args():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("input", nargs="?", default="-",
                   help="JSONL input file (default: stdin)")
    p.add_argument("-o", "--output", default="-",
                   help="CSV output file (default: stdout)")
    p.add_argument("--columns",
                   help="comma-separated column order (default: keys of first row)")
    return p.parse_args()


def open_in(path):
    return open(path, encoding="utf-8") if path != "-" else sys.stdin


def open_out(path):
    return open(path, "w", newline="", encoding="utf-8") if path != "-" else sys.stdout


def _row_values(row, columns):
    return [row.get(col, "") if row.get(col) is not None else "" for col in columns]


def main():
    args = parse_args()
    columns = args.columns.split(",") if args.columns else None

    with open_in(args.input) as in_fh, open_out(args.output) as out_fh:
        writer = csv.writer(out_fh, quoting=csv.QUOTE_MINIMAL,
                            doublequote=True, lineterminator="\r\n")
        header_written = False

        for lineno, line in enumerate(in_fh, 1):
            if not line.strip():
                continue
            try:
                row = json.loads(line)
            except json.JSONDecodeError as e:
                print("invalid JSON on line %d: %s" % (lineno, e), file=sys.stderr)
                sys.exit(1)

            if not header_written:
                if columns is None:
                    columns = list(row.keys())
                writer.writerow(columns)
                header_written = True

            writer.writerow(_row_values(row, columns))

        if not header_written:
            writer.writerow(columns or [])


if __name__ == "__main__":
    main()
