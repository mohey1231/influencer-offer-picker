# Server version (outmark.sa/influencers-offer/)

The pages in the repo root talk to this PHP API when they are served from outmark.sa
(`window.__INF_API`), and to Supabase anywhere else.

- `api/index.php` — one endpoint, `?a=<action>`; creates its MySQL tables on first use (prefix `inf_`).
- `api/config.php` — NOT in git. Holds `db_name`, `db_user`, `db_pass`, `secret`, `import_token`.
- Uploaded files are stored in `api/files/` (denied to the web, served only through 5-minute signed links).
