<?php

declare(strict_types=1);

namespace MicroCms;

use finfo;
use InvalidArgumentException;
use RuntimeException;

/**
 * Multi-storage media handler (Local disk default, or Remote FTP via ext-ftp).
 * Enforces strict MIME allowlist, filename sanitization, and anti-execution protection.
 */
final class Storage
{
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
        'application/pdf' => 'pdf',
        'video/webm' => 'webm',
        'video/mp4' => 'mp4',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly SitePublisher $publisher,
    ) {
    }

    public function activeDriver(): string
    {
        if (Bootstrap::env('FTP_HOST') && Bootstrap::env('FTP_USER')) {
            return 'ftp';
        }
        return 'local';
    }

    public function listMedia(int $page = 1, int $limit = 24): array
    {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $offset = ($page - 1) * $limit;

        $totalDocs = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn();
        $stmt = $this->db->pdo()->prepare('SELECT * FROM media ORDER BY id DESC LIMIT :limit OFFSET :offset');
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $docs = array_map(fn (array $row): array => $this->formatMedia($row), $rows);
        $totalPages = max(1, (int) ceil($totalDocs / $limit));

        return [
            'docs' => $docs,
            'totalDocs' => $totalDocs,
            'limit' => $limit,
            'totalPages' => $totalPages,
            'page' => $page,
            'pagingCounter' => $offset + 1,
            'hasPrevPage' => $page > 1,
            'hasNextPage' => $page < $totalPages,
            'prevPage' => $page > 1 ? $page - 1 : null,
            'nextPage' => $page < $totalPages ? $page + 1 : null,
        ];
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM media WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->formatMedia($row) : null;
    }

    public function upload(array $file, string $alt): array
    {
        $alt = trim($alt);
        if ($alt === '') {
            throw new InvalidArgumentException('Alt text is required for uploaded media.');
        }

        if (!isset($file['tmp_name'], $file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('File upload failed or no file was provided.');
        }

        $tmpPath = (string) $file['tmp_name'];
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            throw new InvalidArgumentException('Uploaded temporary file is not readable.');
        }

        $maxBytes = ((int) (Bootstrap::env('MAX_UPLOAD_MB', '10') ?: '10')) * 1024 * 1024;
        $filesize = (int) filesize($tmpPath);
        if ($filesize <= 0 || $filesize > $maxBytes) {
            throw new InvalidArgumentException('File size exceeds allowed limit.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = (string) ($finfo->file($tmpPath) ?: 'application/octet-stream');
        if (!isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
            throw new InvalidArgumentException("Unsupported or disallowed file type: {$mimeType}");
        }

        $ext = self::ALLOWED_MIME_TYPES[$mimeType];
        $originalName = basename((string) ($file['name'] ?? ('file.' . $ext)));
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $base), '-'));
        if ($slug === '') {
            $slug = 'asset';
        }
        $filename = $slug . '-' . bin2hex(random_bytes(4)) . '.' . $ext;

        $driver = $this->activeDriver();
        if ($driver === 'ftp') {
            $url = $this->uploadToFtp($tmpPath, $filename);
        } else {
            $url = $this->saveLocally($tmpPath, $filename);
        }

        $now = Bootstrap::nowIso();
        $stmt = $this->db->pdo()->prepare('
            INSERT INTO media (filename, original_name, mime_type, filesize, alt, url, storage_driver, created_at, updated_at)
            VALUES (:filename, :original, :mime, :size, :alt, :url, :driver, :created, :updated)
        ');
        $stmt->execute([
            ':filename' => $filename,
            ':original' => $originalName,
            ':mime' => $mimeType,
            ':size' => $filesize,
            ':alt' => $alt,
            ':url' => $url,
            ':driver' => $driver,
            ':created' => $now,
            ':updated' => $now,
        ]);

        $this->publisher->markDirty();
        $id = (int) $this->db->pdo()->lastInsertId();
        return $this->findById($id) ?? ['id' => $id, 'filename' => $filename, 'url' => $url, 'alt' => $alt];
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM media WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            return false;
        }

        $filename = (string) $row['filename'];
        $driver = (string) ($row['storage_driver'] ?? 'local');

        if ($driver === 'ftp') {
            $this->deleteFromFtp($filename);
        } else {
            $path = $this->resolveSafeLocalPath($filename);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        }

        $this->db->pdo()->prepare('DELETE FROM media WHERE id = :id')->execute([':id' => $id]);
        $this->publisher->markDirty();
        return true;
    }

    public function serveLocal(string $filename, bool $headOnly = false): void
    {
        $safeFilename = basename($filename);
        $path = $this->resolveSafeLocalPath($safeFilename);
        if ($path === null || !is_file($path)) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            if (!$headOnly) {
                echo json_encode(['error' => 'Media file not found']);
            }
            exit;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) ($finfo->file($path) ?: 'application/octet-stream');
        header("Content-Type: {$mime}");
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        if (!$headOnly) {
            readfile($path);
        }
        exit;
    }

    private function saveLocally(string $tmpPath, string $filename): string
    {
        $dir = Bootstrap::mediaDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Unable to create media directory: {$dir}");
        }

        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Options -Indexes\n<FilesMatch \"\\.ph(p[0-9]?|tml|ar)$\">\n  Require all denied\n</FilesMatch>\n");
        }

        $dest = $dir . '/' . $filename;
        $moved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $dest) : copy($tmpPath, $dest);
        if (!$moved) {
            throw new RuntimeException('Failed to store uploaded file locally.');
        }

        return '/api/media/file/' . rawurlencode($filename);
    }

    private function uploadToFtp(string $tmpPath, string $filename): string
    {
        if (!function_exists('ftp_connect')) {
            throw new RuntimeException('PHP FTP extension (ext-ftp) is not installed.');
        }

        $host = (string) Bootstrap::env('FTP_HOST', '');
        $user = (string) Bootstrap::env('FTP_USER', '');
        $pass = (string) Bootstrap::env('FTP_PASSWORD', '');
        $port = (int) (Bootstrap::env('FTP_PORT', '21') ?: '21');
        $secure = Bootstrap::env('FTP_SECURE', 'false') === 'true';
        $remoteDir = '/' . trim((string) Bootstrap::env('FTP_REMOTE_DIR', '/media'), '/');

        $conn = $secure && function_exists('ftp_ssl_connect')
            ? @ftp_ssl_connect($host, $port, 15)
            : @ftp_connect($host, $port, 15);

        if (!$conn) {
            throw new RuntimeException("Unable to connect to FTP server: {$host}");
        }

        try {
            if (!@ftp_login($conn, $user, $pass)) {
                throw new RuntimeException('FTP authentication failed.');
            }
            @ftp_pasv($conn, true);
            @ftp_mkdir($conn, $remoteDir);
            if (!@ftp_put($conn, "{$remoteDir}/{$filename}", $tmpPath, FTP_BINARY)) {
                throw new RuntimeException('Failed to upload file via FTP.');
            }
        } finally {
            @ftp_close($conn);
        }

        $publicBase = rtrim((string) (Bootstrap::env('FTP_PUBLIC_URL') ?: "https://{$host}/media"), '/');
        return "{$publicBase}/{$filename}";
    }

    private function deleteFromFtp(string $filename): void
    {
        if (!function_exists('ftp_connect')) {
            return;
        }
        $host = (string) Bootstrap::env('FTP_HOST', '');
        $user = (string) Bootstrap::env('FTP_USER', '');
        $pass = (string) Bootstrap::env('FTP_PASSWORD', '');
        $port = (int) (Bootstrap::env('FTP_PORT', '21') ?: '21');
        $secure = Bootstrap::env('FTP_SECURE', 'false') === 'true';
        $remoteDir = '/' . trim((string) Bootstrap::env('FTP_REMOTE_DIR', '/media'), '/');

        $conn = $secure && function_exists('ftp_ssl_connect')
            ? @ftp_ssl_connect($host, $port, 15)
            : @ftp_connect($host, $port, 15);
        if (!$conn) {
            return;
        }
        try {
            if (@ftp_login($conn, $user, $pass)) {
                @ftp_pasv($conn, true);
                @ftp_delete($conn, "{$remoteDir}/{$filename}");
            }
        } finally {
            @ftp_close($conn);
        }
    }

    private function resolveSafeLocalPath(string $filename): ?string
    {
        $base = realpath(Bootstrap::mediaDir());
        if ($base === false) {
            return null;
        }
        $candidate = realpath($base . '/' . basename($filename));
        if ($candidate === false || !str_starts_with($candidate, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $candidate;
    }

    private function formatMedia(array $row): array
    {
        $url = (string) $row['url'];
        $fullUrl = str_starts_with($url, 'http://') || str_starts_with($url, 'https://')
            ? $url
            : Bootstrap::publicCmsUrl() . $url;

        return [
            'id' => (int) $row['id'],
            'filename' => (string) $row['filename'],
            'originalName' => (string) ($row['original_name'] ?? ''),
            'mimeType' => (string) $row['mime_type'],
            'filesize' => (int) $row['filesize'],
            'alt' => (string) $row['alt'],
            'url' => $url,
            'fullUrl' => $fullUrl,
            'storageDriver' => (string) ($row['storage_driver'] ?? 'local'),
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
    }
}
