<?php

declare(strict_types=1);

namespace MicroCms;

use PDO;
use RuntimeException;

/**
 * Multi-database PDO adapter.
 *
 * Switches automatically via DATABASE_URI:
 *   - file:./data/cms.db (SQLite default)
 *   - mysql://user:pass@host:3306/dbname
 *   - postgres://user:pass@host:5432/dbname
 */
final class Database
{
    private PDO $pdo;
    private string $driver;

    public function __construct(?string $uri = null)
    {
        $uri = $uri ?: (Bootstrap::env('DATABASE_URI') ?: Bootstrap::env('DATABASE_URL') ?: ('file:' . Bootstrap::dataDir() . '/cms.db'));

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if (str_starts_with($uri, 'postgres://') || str_starts_with($uri, 'postgresql://')) {
            $parts = parse_url($uri);
            if ($parts === false) {
                throw new RuntimeException('Invalid PostgreSQL DATABASE_URI.');
            }
            $host = $parts['host'] ?? '127.0.0.1';
            $port = $parts['port'] ?? 5432;
            $db = ltrim((string) ($parts['path'] ?? ''), '/');
            $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
            $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';
            $dsn = "pgsql:host={$host};port={$port};dbname={$db}";
            $this->pdo = new PDO($dsn, $user, $pass, $options);
            $this->driver = 'pgsql';
        } elseif (str_starts_with($uri, 'mysql://')) {
            $parts = parse_url($uri);
            if ($parts === false) {
                throw new RuntimeException('Invalid MySQL DATABASE_URI.');
            }
            $host = $parts['host'] ?? '127.0.0.1';
            $port = $parts['port'] ?? 3306;
            $db = ltrim((string) ($parts['path'] ?? ''), '/');
            $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
            $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';
            $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
            $this->pdo = new PDO($dsn, $user, $pass, $options);
            $this->driver = 'mysql';
        } else {
            $path = $uri;
            if (str_starts_with($path, 'sqlite://')) {
                $path = substr($path, 9);
            } elseif (str_starts_with($path, 'sqlite:')) {
                $path = substr($path, 7);
            } elseif (str_starts_with($path, 'file:')) {
                $path = substr($path, 5);
            }

            if ($path !== ':memory:') {
                if (!str_starts_with($path, '/')) {
                    $path = Bootstrap::baseDir() . '/' . ltrim($path, './');
                }
                $dir = dirname($path);
                if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new RuntimeException("Unable to create SQLite directory: {$dir}");
                }
            }

            $this->pdo = new PDO("sqlite:{$path}", null, null, $options);
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
            $this->driver = 'sqlite';
        }

        $this->ensureSchema();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function ensureSchema(): void
    {
        $pk = match ($this->driver) {
            'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'BIGSERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };

        $text = $this->driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
        $short = 'VARCHAR(191)';

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id {$pk},
                email {$short} NOT NULL UNIQUE,
                name {$short} NOT NULL DEFAULT '',
                role VARCHAR(50) NOT NULL DEFAULT 'admin',
                password_hash VARCHAR(255) NOT NULL,
                api_token_hash VARCHAR(64) NULL,
                created_at VARCHAR(40) NOT NULL,
                updated_at VARCHAR(40) NOT NULL
            )
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS media (
                id {$pk},
                filename {$short} NOT NULL UNIQUE,
                original_name {$short} NOT NULL DEFAULT '',
                mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
                filesize BIGINT NOT NULL DEFAULT 0,
                alt TEXT NOT NULL,
                url TEXT NOT NULL,
                storage_driver VARCHAR(40) NOT NULL DEFAULT 'local',
                created_at VARCHAR(40) NOT NULL,
                updated_at VARCHAR(40) NOT NULL
            )
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS entries (
                id {$pk},
                collection VARCHAR(80) NOT NULL,
                slug {$short} NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'published',
                data_json {$text} NOT NULL,
                created_at VARCHAR(40) NOT NULL,
                updated_at VARCHAR(40) NOT NULL
            )
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS globals (
                slug VARCHAR(80) PRIMARY KEY,
                data_json {$text} NOT NULL,
                updated_at VARCHAR(40) NOT NULL
            )
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS login_attempts (
                id {$pk},
                key_hash VARCHAR(64) NOT NULL,
                attempted_at BIGINT NOT NULL
            )
        ");

        if ($this->driver === 'sqlite' || $this->driver === 'pgsql') {
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_entries_collection_status ON entries (collection, status)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_entries_collection_slug ON entries (collection, slug)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_key ON login_attempts (key_hash, attempted_at)');
        } else {
            $this->createMysqlIndexIfMissing('entries', 'idx_entries_collection_status', '(collection, status)');
            $this->createMysqlIndexIfMissing('entries', 'idx_entries_collection_slug', '(collection, slug)');
            $this->createMysqlIndexIfMissing('login_attempts', 'idx_login_attempts_key', '(key_hash, attempted_at)');
        }
    }

    private function createMysqlIndexIfMissing(string $table, string $indexName, string $columns): void
    {
        $stmt = $this->pdo->prepare('SHOW INDEX FROM `' . $table . '` WHERE Key_name = :name');
        $stmt->execute([':name' => $indexName]);
        if (!$stmt->fetch()) {
            $this->pdo->exec("CREATE INDEX {$indexName} ON `{$table}` {$columns}");
        }
    }
}
