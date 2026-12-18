RANA HOUSE POWER — WEBSITE VERSION (PHP, cPanel)
================================================

1. UPLOAD
   cPanel → File Manager → public_html → Upload → choose rana-solar.zip
   Right-click the zip → Extract. You now have the folder public_html/solar
   (Rename the folder if you like; the address follows the folder name.)

2. PHP VERSION
   cPanel → MultiPHP Manager (or "Select PHP Version") → choose PHP 8.1 or newer
   for your domain. (7.4 also works.)

3. SETUP
   Open  https://YOURDOMAIN/solar/setup.php
   - choose a dashboard password (8+ characters)
   - paste your SolisCloud Key ID and Key Secret (same ones the Mac uses)
   - press "Save & test connections" — all lines should show ✅

4. CRON (makes everything automatic)
   cPanel → Cron Jobs → "Once Per Five Minutes" → paste the command shown
   on the setup page → Add New Cron Job.

5. OPEN
   https://YOURDOMAIN/solar/  → sign in → on your phone: Share → Add to Home Screen.

Notes
- Your data already inside: all readings, bills, settings, solar history, weather history.
- Private files (data/, app/) are blocked from the web by .htaccess.
- If the SolisCloud test fails with a connection error, your host is blocking
  port 13333. Ask support: "Please allow outgoing connections to
  www.soliscloud.com on port 13333." Everything else keeps working meanwhile.
- Daily backups of your data: data/backups/ (last 60 days).
