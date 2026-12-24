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
