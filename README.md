# Travitell Egypt — نظام إدارة الأسطول والليموزين

Live: https://travitellegypt.com

Arabic RTL fleet/limousine operations system: shifts & daily manifest, revenue
sheets, custody & safe, hotel/casino receivables, drivers & commissions,
cars & maintenance, smart GPS attendance with selfie, bookings, live fleet
board, profitability, client tracking links and trip ratings.

## Layout
- Repo root mirrors the site `public_html` (index.html, api.php, track.html,
  rate.html, assets/, .htaccess). Hostinger Git deployment targets public_html.
- `database/` — schema.sql + idempotent migrations (never served over HTTP).
- `docs/` — deployment notes and feature progress.
- `tests/` — static checks.

## Secrets
`config.php` (DB credentials), `install.lock` and `uploads/` are gitignored
and exist only on the server. Never commit them.
