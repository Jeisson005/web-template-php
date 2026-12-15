# Project Map: Web Template PHP

## 1. High-Level Vision
`web-template-php` is the PHP-backend branch of `web-template`. It pairs **Astro Static Site Generation (SSG)** with a zero-framework, ultra-low-inode **Micro-CMS PHP** so production sites run entirely on standard PHP/Apache shared hosting (cPanel) with **no Node.js runtime in production**, while keeping `frontend/` 100% compatible with upstream `web-template`.

---

## 2. System Status & Module Map

| Module | Location | Status | Description |
|---|---|---|---|
| **Micro-CMS Core** | `cms/src/` | **Stable** | Zero-dependency PHP 8.1+ headless CMS (< 30 files/inodes) with Payload-compatible REST API. |
| **Declarative Schema** | `cms/config/schema.php` | **Stable** | Code-first definitions for `Pages` (with drafts & SEO), `Messages`, plus built-in `Media`, `Users`, and `Deploy`. |
| **Admin UI** | `cms/src/AdminController.php` & `Views.php` | **Stable** | Self-contained, white-label `/admin` panel (setup, login, CSRF, rate limiting, CRUD, media library, publish bar). |
| **Site Publisher** | `cms/src/SitePublisher.php` & `bin/publish-pending.php` | **Stable** | Manual batch publishing with dirty flag and latest-wins single pending queue (Bitbucket / GitHub / generic). |
| **Frontend SSG** | `frontend/` | **Stable** | Astro v7 static site generator inherited from `web-template` with Tailwind CSS v4 and Pagefind. |
| **Orchestration** | `docker-compose.yml` | **Stable** | Multi-container setup for PHP CMS (`php:8.3-apache`, port 3000) and Astro Frontend (port 4321). |

---

## 3. Global Technical Strategy

- **Zero Node.js in Production**: Node 22 runs only during CI/local Astro builds. Production serves pure static HTML/CSS/JS plus lightweight PHP 8.1+.
- **Ultra-Low Inode Footprint**: Zero heavy frameworks or `vendor/` trees in `cms/` — ideal for cPanel shared hosting accounts hosting multiple sites.
- **Database Engine Agnostic**: Embedded SQLite by default, dynamically switching to MySQL or PostgreSQL via `DATABASE_URI`.
- **Clean Upstream Inheritance**: Because `cms/` preserves the exact `/api/*` JSON contract and Lexical AST shape expected by `frontend/`, improvements from `Jeisson005/web-template` merge cleanly into `web-template-php`.
