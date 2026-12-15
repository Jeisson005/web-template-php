<?php

declare(strict_types=1);

namespace MicroCms;

use PDO;
use RuntimeException;

/**
 * Authentication, Session, CSRF, API Token, and Rate-Limiting service.
 */
final class Auth
{
    private const MAX_LOGIN_ATTEMPTS = 10;
    private const LOCKOUT_WINDOW_SECONDS = 900; // 15 minutes

    public function __construct(private readonly Database $db)
    {
    }

    public function startSession(): void
    {
        if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $secure = Bootstrap::isHttps();
        session_name('microcms_sid');
        session_set_cookie_params([
            'lifetime' => 86400 * 7,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public function bootstrapAdminFromEnv(): void
    {
        if ($this->hasUsers()) {
            return;
        }
        $email = Bootstrap::env('CMS_ADMIN_EMAIL');
        $password = Bootstrap::env('CMS_ADMIN_PASSWORD');
        if ($email && $password && filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($password) >= 8) {
            $this->createUser($email, $password, Bootstrap::env('CMS_ADMIN_NAME', 'Administrator') ?: 'Administrator', 'admin');
        }
    }

    public function hasUsers(): bool
    {
        $count = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        return $count > 0;
    }

    public function currentUser(): ?array
    {
        // 1. Check Bearer / API-Key header first (for CI, tests, and headless integrations)
        $authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($authHeader !== '') {
            $token = '';
            if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m) === 1) {
                $token = trim($m[1]);
            } elseif (preg_match('/^users\s+API-Key\s+(.+)$/i', $authHeader, $m) === 1) {
                $token = trim($m[1]);
            }

            if ($token !== '') {
                $hash = hash('sha256', $token);
                $stmt = $this->db->pdo()->prepare('SELECT id, email, name, role, created_at, updated_at FROM users WHERE api_token_hash = :hash LIMIT 1');
                $stmt->execute([':hash' => $hash]);
                $row = $stmt->fetch();
                if ($row) {
                    return $this->formatUser($row);
                }
            }
        }

        // 2. Check PHP session cookie
        $this->startSession();
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            return null;
        }

        $stmt = $this->db->pdo()->prepare('SELECT id, email, name, role, created_at, updated_at FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => (int) $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            unset($_SESSION['user_id']);
            return null;
        }

        return $this->formatUser($row);
    }

    /**
     * @return array{ok: bool, user?: array, error?: string, status?: int}
     */
    public function login(string $email, string $password, string $ip = '127.0.0.1'): array
    {
        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '' || $password === '') {
            return ['ok' => false, 'error' => 'Email and password are required.', 'status' => 400];
        }

        if ($this->isRateLimited($normalizedEmail, $ip)) {
            return ['ok' => false, 'error' => 'Too many failed login attempts. Please wait 15 minutes.', 'status' => 429];
        }

        $stmt = $this->db->pdo()->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
        $stmt->execute([':email' => $normalizedEmail]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, (string) $row['password_hash'])) {
            $this->recordFailedAttempt($normalizedEmail, $ip);
            return ['ok' => false, 'error' => 'Invalid email or password.', 'status' => 401];
        }

        $this->clearAttempts($normalizedEmail, $ip);

        $this->startSession();
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user_id'] = (int) $row['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        return ['ok' => true, 'user' => $this->formatUser($row)];
    }

    public function logout(): void
    {
        $this->startSession();
        $_SESSION = [];
        if (PHP_SAPI !== 'cli' && ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public function csrfToken(): string
    {
        $this->startSession();
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public function verifyCsrf(?string $token): bool
    {
        $this->startSession();
        $expected = (string) ($_SESSION['csrf_token'] ?? '');
        if ($expected === '' || $token === null || $token === '') {
            return false;
        }
        return hash_equals($expected, $token);
    }

    public function listUsers(): array
    {
        $rows = $this->db->pdo()->query('SELECT id, email, name, role, api_token_hash, created_at, updated_at FROM users ORDER BY id ASC')->fetchAll();
        return array_map(fn (array $row): array => $this->formatUser($row, true), $rows);
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, email, name, role, api_token_hash, created_at, updated_at FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->formatUser($row, true) : null;
    }

    public function createUser(string $email, string $password, string $name = '', string $role = 'admin'): array
    {
        $normalizedEmail = strtolower(trim($email));
        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid email address is required.');
        }
        if (strlen($password) < 8) {
            throw new RuntimeException('Password must be at least 8 characters long.');
        }

        $exists = $this->db->pdo()->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $exists->execute([':email' => $normalizedEmail]);
        if ($exists->fetch()) {
            throw new RuntimeException('A user with this email already exists.');
        }

        $now = Bootstrap::nowIso();
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hash = password_hash($password, $algo);

        $stmt = $this->db->pdo()->prepare('
            INSERT INTO users (email, name, role, password_hash, created_at, updated_at)
            VALUES (:email, :name, :role, :hash, :created, :updated)
        ');
        $stmt->execute([
            ':email' => $normalizedEmail,
            ':name' => trim($name),
            ':role' => in_array($role, ['admin', 'editor'], true) ? $role : 'admin',
            ':hash' => $hash,
            ':created' => $now,
            ':updated' => $now,
        ]);

        $id = (int) $this->db->pdo()->lastInsertId();
        return $this->findById($id) ?? ['id' => $id, 'email' => $normalizedEmail];
    }

    public function updateUser(int $id, array $data): array
    {
        $existing = $this->findById($id);
        if (!$existing) {
            throw new RuntimeException('User not found.');
        }

        $email = isset($data['email']) ? strtolower(trim((string) $data['email'])) : $existing['email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid email address is required.');
        }

        $name = isset($data['name']) ? trim((string) $data['name']) : $existing['name'];
        $role = isset($data['role']) && in_array($data['role'], ['admin', 'editor'], true) ? $data['role'] : $existing['role'];
        $now = Bootstrap::nowIso();

        if (!empty($data['password'])) {
            $password = (string) $data['password'];
            if (strlen($password) < 8) {
                throw new RuntimeException('Password must be at least 8 characters long.');
            }
            $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
            $stmt = $this->db->pdo()->prepare('
                UPDATE users SET email = :email, name = :name, role = :role, password_hash = :hash, updated_at = :updated WHERE id = :id
            ');
            $stmt->execute([
                ':email' => $email,
                ':name' => $name,
                ':role' => $role,
                ':hash' => password_hash($password, $algo),
                ':updated' => $now,
                ':id' => $id,
            ]);
        } else {
            $stmt = $this->db->pdo()->prepare('
                UPDATE users SET email = :email, name = :name, role = :role, updated_at = :updated WHERE id = :id
            ');
            $stmt->execute([
                ':email' => $email,
                ':name' => $name,
                ':role' => $role,
                ':updated' => $now,
                ':id' => $id,
            ]);
        }

        return $this->findById($id) ?? $existing;
    }

    public function deleteUser(int $id, int $actingUserId): void
    {
        if ($id === $actingUserId) {
            throw new RuntimeException('You cannot delete your own active account.');
        }
        $count = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count <= 1) {
            throw new RuntimeException('Cannot delete the last remaining user.');
        }
        $stmt = $this->db->pdo()->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    public function regenerateApiToken(int $userId): string
    {
        $token = 'mcms_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $token);
        $stmt = $this->db->pdo()->prepare('UPDATE users SET api_token_hash = :hash, updated_at = :updated WHERE id = :id');
        $stmt->execute([
            ':hash' => $hash,
            ':updated' => Bootstrap::nowIso(),
            ':id' => $userId,
        ]);
        return $token;
    }

    /**
     * Generic DB-backed sliding-window rate limiter reusable by custom endpoints (e.g. public forms).
     * Returns true if allowed (and records the hit); false if the rate limit is exceeded.
     */
    public function checkRateLimit(string $scope, string $identifier, int $maxHits = 10, int $windowSeconds = 60): bool
    {
        $now = time();
        $cutoff = $now - $windowSeconds;
        $key = hash('sha256', "rl:{$scope}:{$identifier}");

        $this->db->pdo()->prepare('DELETE FROM login_attempts WHERE key_hash = :key AND attempted_at < :cutoff')
            ->execute([':key' => $key, ':cutoff' => $cutoff]);

        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM login_attempts WHERE key_hash = :key AND attempted_at >= :cutoff');
        $stmt->execute([':key' => $key, ':cutoff' => $cutoff]);
        if (((int) $stmt->fetchColumn()) >= $maxHits) {
            return false;
        }

        $this->db->pdo()->prepare('INSERT INTO login_attempts (key_hash, attempted_at) VALUES (:key, :at)')
            ->execute([':key' => $key, ':at' => $now]);

        return true;
    }

    private function formatUser(array $row, bool $includeTokenState = false): array
    {
        $user = [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'name' => (string) ($row['name'] ?? ''),
            'role' => (string) ($row['role'] ?? 'admin'),
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
        if ($includeTokenState) {
            $user['hasApiToken'] = !empty($row['api_token_hash']);
        }
        return $user;
    }

    private function attemptKey(string $email, string $ip): string
    {
        return hash('sha256', $email . '|' . $ip);
    }

    private function isRateLimited(string $email, string $ip): bool
    {
        $cutoff = time() - self::LOCKOUT_WINDOW_SECONDS;
        $this->db->pdo()->prepare('DELETE FROM login_attempts WHERE attempted_at < :cutoff')->execute([':cutoff' => $cutoff]);

        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM login_attempts WHERE key_hash = :key AND attempted_at >= :cutoff');
        $stmt->execute([':key' => $this->attemptKey($email, $ip), ':cutoff' => $cutoff]);
        return ((int) $stmt->fetchColumn()) >= self::MAX_LOGIN_ATTEMPTS;
    }

    private function recordFailedAttempt(string $email, string $ip): void
    {
        $stmt = $this->db->pdo()->prepare('INSERT INTO login_attempts (key_hash, attempted_at) VALUES (:key, :at)');
        $stmt->execute([':key' => $this->attemptKey($email, $ip), ':at' => time()]);
    }

    private function clearAttempts(string $email, string $ip): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM login_attempts WHERE key_hash = :key');
        $stmt->execute([':key' => $this->attemptKey($email, $ip)]);
    }
}
