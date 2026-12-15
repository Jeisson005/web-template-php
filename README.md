# Web Template PHP

A high-performance, ultra-lightweight website starter combining **Astro Static Site Generation** with a zero-framework **PHP 8.1+ Micro-CMS**. Designed to run on standard PHP/Apache shared hosting (cPanel) with **zero Node.js servers in production** and **fewer than 30 CMS files/inodes**, while preserving full API compatibility with [`web-template`](https://github.com/Jeisson005/web-template).

---

## ⚡ Quickstart for Developers

### Prerequisites
- [Docker](https://docs.docker.com/get-docker/) & [Docker Compose](https://docs.docker.com/compose/)
- Or local PHP 8.1+ (with `pdo_sqlite` / `pdo_mysql`) + Node.js 22+ (for Astro build/dev only)

### 1. Clone & Configure
```bash
git clone https://github.com/Jeisson005/web-template-php.git
cd web-template-php
cp .env.example .env
```

### 2. Start the Local Environment
```bash
docker compose up -d --build
```

### 3. Access Services
- **Website Preview**: [http://localhost:4321](http://localhost:4321)
- **CMS Admin Dashboard**: [http://localhost:3000/admin](http://localhost:3000/admin) *(completes initial admin setup on first visit)*
- **CMS Health Check**: [http://localhost:3000/api/health](http://localhost:3000/api/health)
- **Contact Page**: [http://localhost:4321/contact](http://localhost:4321/contact)

---

## 🧭 Architecture Highlights

- **Frontend (`frontend/`)**: Astro v7 in pure static mode (`output: 'static'`) with Tailwind CSS v4 and Pagefind offline search. Inherited directly from `web-template` with zero breaking API changes.
- **CMS (`cms/`)**: Schema-driven **Micro-CMS PHP 8.1+** (~25 files, zero `vendor/` bloat, zero Node server in production).
  - **Multi-database**: SQLite by default (`DATABASE_URI=file:/app/data/cms.db`), switching dynamically to MySQL (`mysql://...`) or PostgreSQL (`postgres://...`).
  - **Payload-compatible REST contract**: Exposes `/api/pages`, `/api/media`, `/api/messages`, `/api/users`, `/api/globals/deploy`, and `POST /api/trigger-build` with Lexical AST serialization.
  - **White-label Admin UI (`/admin`)**: Customizable via `CMS_BRAND_NAME`, `CMS_ACCENT_COLOR`, `CMS_LOGO_URL`, and `cms/public/custom.css`.
  - **Latest-Wins Static Publishing**: Editing marks *"Unpublished changes"* without triggering per-save builds. Pressing **"Publish Site"** queues at most one pending rebuild (compatible with Bitbucket Pipelines, GitHub Actions, or generic webhooks).

---

## 🛠️ Management & Testing Commands

```bash
# View real-time logs
docker compose logs -f

# Run PHP Micro-CMS integration tests inside Docker
docker compose exec cms php tests/run.php

# Build Astro static bundle inside Docker (consuming live PHP CMS)
docker compose exec web npm run build

# Stop all containers
docker compose down
```
