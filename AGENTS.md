# AGENTS.md: Operational Interface for AI Agents

Operational commands, environmental constraints, and codebase conventions for automated agents working on `web-template-php`.

---

## 1. Explicit Commands

| Action | Working Directory | Command | Notes |
|---|---|---|---|
| **Build Frontend** | `frontend/` | `npm run build` | Compiles Astro SSG against PHP CMS and generates Pagefind index in `dist/`. |
| **Dev Frontend** | `frontend/` | `npm run dev` | Starts Astro dev server on `http://0.0.0.0:4321`. |
| **Dev CMS (PHP)** | `cms/` | `php -S 0.0.0.0:3000 -t public public/index.php` | Runs PHP Micro-CMS locally without Docker (needs PHP 8.1+ & `pdo_sqlite`). |
| **Test CMS** | `cms/` | `php tests/run.php` | Runs zero-dependency PHP integration suite. |
| **CMS Status CLI** | `cms/` | `php bin/cli.php status` | Inspects DB driver, storage driver, user count, and publish status. |
| **Start Stack** | Root | `docker compose up -d --build` | Launches PHP CMS (port 3000) and Astro Web (port 4321). |
| **Stop Stack** | Root | `docker compose down` | Halts containers without deleting data volumes. |

---

## 2. Environment & Tooling Constraints

- **CMS Runtime**: PHP 8.1+ (Docker uses `php:8.3-apache`). Keep `cms/` framework-free with minimal inodes (no Laravel/Symfony/`vendor/` bloat).
- **Frontend Runtime**: Node.js 22 LTS (`npm` only; do not introduce yarn/pnpm/bun lockfiles).
- **Paths & Imports**: Use the `@/*` alias inside `frontend/src/`.

---

## 3. Mandatory Gotchas & Conventions

1. **Preserve Upstream Frontend Compatibility**:
   `web-template-php` inherits `frontend/` from `Jeisson005/web-template`. Keep the PHP CMS REST contract (`/api/pages`, `/api/messages`, `/api/media`, `/api/trigger-build` + Lexical AST output) compatible so `git merge upstream/main` remains conflict-free.
2. **Schema-First Collections**:
   Add or modify collections in `cms/config/schema.php`. Both `/api/{collection}` and `/admin/collections/{collection}` adapt automatically.
3. **Database Engine Independence**:
   Never hardcode SQLite-only SQL outside `Database::ensureSchema()`. All queries must work across SQLite, MySQL, and PostgreSQL via PDO prepared statements.
4. **Draft Resiliency**:
   Public unauthenticated reads on draft-enabled collections MUST only return `published` entries.
5. **No Per-Document Rebuild Hooks**:
   Saving content only marks the dirty flag (`SitePublisher::markDirty()`). Static rebuilds are triggered exclusively via the manual **"Publish Site"** action or `POST /api/trigger-build`.
6. **Zero Unnecessary Client JavaScript**:
   Keep all Astro UI components native `.astro` files without hydration directives unless strictly required.
