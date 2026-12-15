# Micro-CMS PHP (`cms/`)

Ultra-lightweight, zero-framework, schema-driven PHP 8.1+ headless CMS designed as a drop-in PHP backend replacement for Payload CMS 3 on shared hosting / cPanel (under 30 files/inodes, zero `vendor/`, zero Node.js required in production).

## Key Features

- **Code-First Schema (`config/schema.php`)**: Declare collections, grouped fields, drafts, and public/private access in one file. REST API and Admin UI update automatically.
- **Payload-Compatible REST API**: Returns `{ docs, totalDocs, limit, totalPages, page, ... }` and serializes Markdown content into Lexical-compatible AST so `frontend/` (Astro SSG) works without changes.
- **Multi-Database via `DATABASE_URI`**: Embedded **SQLite** by default (`file:./data/cms.db`), or **MySQL** (`mysql://...`) / **PostgreSQL** (`postgres://...`) via PDO.
- **Multi-Storage Media**: Local disk (`MEDIA_DIR`) by default with strict MIME allowlist and anti-PHP execution `.htaccess`, or native PHP **FTP** (`ext-ftp`).
- **Customizable White-Label Admin (`/admin`)**: Configure `CMS_BRAND_NAME`, `CMS_ACCENT_COLOR`, `CMS_LOGO_URL`, or edit `public/custom.css`.
- **Batch Static Publishing (`SitePublisher`)**: Dirty-state detection ("Unpublished changes"), manual **"Publish Site"** button, and latest-wins single pending queue (supports Bitbucket Pipelines, GitHub Actions, and generic webhooks).

## Local Execution

```bash
# Quick PHP built-in server (requires PHP 8.1+ with pdo_sqlite)
php -S 0.0.0.0:3000 -t public public/index.php

# Run integration tests
php tests/run.php

# CLI helper
php bin/cli.php status
```

## Shared Hosting / cPanel Deployment

1. Upload the `cms/` folder to your PHP domain/subdomain (PHP 8.1+ with `pdo_sqlite` or `pdo_mysql`, `fileinfo`, `curl`).
2. Point the domain document root to `cms/public` (or keep `cms/` as root — the root `.htaccess` blocks `src/`, `data/`, `config/`, `bin/`, and `.env`).
3. Create `.env` from `.env.example` and visit `https://cms.yourdomain.com/admin` to complete the initial admin setup.
4. *(Optional)* Add a 1-minute cPanel cron for queued latest-wins publishes:
   ```cron
   * * * * * cd /path/to/cms && [ -f data/site-publish.pending ] && /usr/local/bin/php bin/publish-pending.php >/dev/null 2>&1
   ```
