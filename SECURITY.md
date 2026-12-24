# Security
- PDO prepared statements everywhere (emulation off); no string-built user input in SQL.
  Table/column names come only from internal whitelists.
- Passwords stored with `password_hash` / verified with `password_verify`.
- Session cookie HttpOnly + SameSite=Lax (+Secure on HTTPS), session ID regenerated on login.
- CSRF token on every POST form; math captcha (bot check) on login.
- Login lockout: 5 failed attempts per username per 15 minutes.
- Output escaped with htmlspecialchars; security headers (nosniff, frame, referrer).
- `config/config.php` is git-ignored and denied by .htaccess; never commit secrets.
- Delete `install.php` after deployment. Change the demo admin password before real use.
- SMS module only queues/logs messages; connect a real SMS gateway API before sending.
- Multi-tenant isolation: `business_id` on all 27 data tables + users; tenant scope enforced
  server-side on every read/write/report/print/backup — never trust client-supplied business_id
  (Admin backup ignores it; only Super Admin may target another business).
- Super Admin cannot open ERP data modules; Admin cannot open Super Admin pages (403).
- Subscription status re-checked from DB on every request; auth_version invalidates old sessions.
- Backup export excludes password hashes; SQL values quoted via PDO::quote.
