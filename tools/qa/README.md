# QA HTTP helper — coderabbit audit (2026-10-29)

Automates the pure-HTTP parts of `docs/QA-2026-10-29-coderabbit-audit.md` (session + CSRF + JSON).
Browser/UI, config and migration steps remain manual.

## Setup

```bash
pip install requests
```

## Usage

```bash
python3 tools/qa/qa_http.py \
  --host https://staging.example.com \
  --email qa@example.com --password 'secret' \
  --slug my-project --client-id abc123
```

Or via environment variables:

```bash
export QA_HOST=https://staging.example.com
export QA_EMAIL=qa@example.com
export QA_PASSWORD=secret
export QA_PROJECT_SLUG=my-project
python3 tools/qa/qa_http.py
```

Run only specific checks:

```bash
python3 tools/qa/qa_http.py --only 06,08,28,37
```

## What it covers (automated)

| QA | Check |
|---|---|
| 06/07 | Plain passwordless code refused at verify-google/apple (ec5_378) |
| 08 | provider=google/apple from a fresh session refused (ec5_103) |
| 13 | /api/handle/apple returns ec5_55 when apple not in AUTH_METHODS |
| 18 | Disabled account cannot request passwordless API code (ec5_212) |
| 19 | Member roster: anonymous 404 ec5_91, manager 200 |
| 25 | /oauth/token bogus grant returns 400 |
| 28 | Media read: traversal 400 ec5_87, plain names 200 |
| 37 | CSV export headers (Content-Type/Disposition/nosniff) |

## What is NOT automated (manual)

- Config/env changes (QA-01, 05, 11-14, 40-43) — edit `.env` + `php artisan config:clear`
- Browser flows (OAuth redirects, phpinfo, dataviewer, CSV rendering, import picker) — use the two-tab flow
- Account/project/entry setup steps — create via the UI first, then feed uuids/slugs to the script
- Multipart uploads (QA-26/27) — use browser network panel
- QA-09 needs a 5+ minute wait for the pending row to expire

## Notes

- `--client-id` is the OAuth `client_id` of a staging app (create one under Project → Apps and copy its id). It is used by QA-25, which posts a bogus grant to `/oauth/token` to confirm a 400 and that existing tokens are not wiped.
- QA-06/07 prompts for the code emailed by the passwordless form, so run the script in an interactive terminal (a TTY) — not piped, in CI, or in the background — otherwise `input()` cannot read your keystrokes.
- The script seeds a session via `GET /login` and reuses cookies across requests.
- CSRF is sent as `X-XSRF-TOKEN` (value of the `XSRF-TOKEN` cookie).
- External API checks (`/api/handle/*`, `/api/login/*`, `/oauth/token`) need no session/CSRF.
- For QA-34 (self-parent upload) and QA-35 (uuid reuse) pass the payload via the app or a custom curl; not in this script.
