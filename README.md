# Rana House Power dashboard

Solar (SolisCloud) + LESCO bill dashboard for a home in Lahore. Plain PHP 7.0+, runs on cPanel shared hosting.

- `index.php` – web entry (dashboard, login, `api/*`, `/health`)
- `setup.php` – one-time setup: password, SolisCloud keys, alerts, backups, email report, updates
- `cron.php` – every 5 minutes: SolisCloud data, weather, NEPRA, alerts, backup, monthly report, self-update
- `app/` – program code and the dashboard page (blocked from the web)
- `data/` – **not in this repository**: readings, bills, settings and secrets live only on the server

The live site updates itself from this repository (`app/VERSION`) every hour and rolls back if the new version fails its health check.
