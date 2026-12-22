# Browser tests (Playwright)

Run against the **local development server only** (default `http://adminpp.localhost`).

```
cd tests/e2e
npm install
npx playwright install chromium
cp .env.example .env      # fill in your local admin login
npx playwright test       # ~30 s; report: npx playwright show-report
```

Before each run `setup-db.php` prepares the local database (`.env.localhost`):
it creates or resets the account `E2E_UNIT_EMAIL` (status `unit`) and removes
vehicles left over from failed runs (callsign `E2E-…`). It refuses to run
unless `SYSTEM=win`, the database host is local and the URL contains `localhost`.

The tests create and delete one vehicle per run and log in several times.
