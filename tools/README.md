# tools/

Ad-hoc, read-only SQL helpers and their converters. No application code lives here.

## Regex / readme exports

`export-question-regex.sql` and `export-readme-inputs.sql` export one row per
input across all projects with a non-null `project_extra` ("all with
structure"), ordered by `project_ref, input_ref`. The `count-*.sql` companions
have the identical `FROM/WHERE` and must return the export's line count.

Output is JSONL — one `JSON_OBJECT` per line, no header — so embedded
tabs/newlines/backslashes in question text or patterns cannot be confused with
field separators. Keep `--raw` so the JSON `\` escapes are written verbatim.

Run (read-only, streams with `--quick`):

```bash
mysql --default-character-set=utf8mb4 --batch --raw --skip-column-names --quick \
  < tools/export-question-regex.sql \
  | python3 tools/qa/jsonl_to_csv.py > export.csv
```

Verify: the count query run in the same window must equal the JSONL line count
(no `-1`, there is no header). The converter writes RFC 4180 CSV
(`QUOTE_MINIMAL`, `doublequote=True`); it performs no `trim()`, delimiter
stripping, or HTML decoding, and preserves values byte-for-byte.

Regenerating `tests/Fixtures/legacy-question-regex-*.php`: dedupe the audited
`regex` column into the valid/malformed fixture files; they are exercised by
`RuleTextInputLegacyRegexTest`.
