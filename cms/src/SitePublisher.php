<?php

declare(strict_types=1);

namespace MicroCms;

/**
 * Manual batch site publisher with "latest-wins" queuing.
 *
 * - Editing content never triggers per-document rebuilds; it only sets the dirty flag.
 * - Clicking "Publish Site" (or calling POST /api/trigger-build) queues at most ONE
 *   pending build request and starts it immediately if no deploy is currently running.
 * - Supports Bitbucket Pipelines, GitHub Actions repository_dispatch, and generic webhooks.
 */
final class SitePublisher
{
    public const STARTED = 'started';
    public const QUEUED = 'queued';
    public const IDLE = 'idle';
    public const FAILED = 'failed';

    private const DEPLOY_SECONDS = 300;

    public function __construct(private readonly Database $db)
    {
    }

    public function webhookUrl(): ?string
    {
        return Bootstrap::env('BUILD_WEBHOOK_URL') ?: Bootstrap::env('SITE_BUILD_HOOK_URL');
    }

    public function webhookToken(): ?string
    {
        return Bootstrap::env('BUILD_WEBHOOK_TOKEN') ?: Bootstrap::env('SITE_BUILD_HOOK_TOKEN');
    }

    public function enabled(): bool
    {
        return $this->webhookUrl() !== null;
    }

    public function pendingFile(): string
    {
        return $this->stateDir() . '/site-publish.pending';
    }

    private function dirtyFile(): string
    {
        return $this->stateDir() . '/site-publish.dirty';
    }

    private function lastStartFile(): string
    {
        return $this->stateDir() . '/site-publish.last-start';
    }

    private function lockFile(): string
    {
        return $this->stateDir() . '/site-publish.lock';
    }

    public function markDirty(): void
    {
        @touch($this->dirtyFile());
    }

    /**
     * Current UI badge status: 'queued' | 'publishing' | 'dirty' | 'idle'
     */
    public function status(): string
    {
        if (is_file($this->pendingFile())) {
            return 'queued';
        }
        $last = is_file($this->lastStartFile()) ? (int) filemtime($this->lastStartFile()) : 0;
        $dirty = is_file($this->dirtyFile()) ? (int) filemtime($this->dirtyFile()) : 0;

        if ($last > 0 && (time() - $last) < self::DEPLOY_SECONDS && ($dirty === 0 || $dirty <= $last)) {
            return 'publishing';
        }
        if ($dirty > 0 && ($last === 0 || $dirty > $last)) {
            return 'dirty';
        }
        return 'idle';
    }

    public function getDeployGlobal(): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT data_json, updated_at FROM globals WHERE slug = :slug LIMIT 1');
        $stmt->execute([':slug' => 'deploy']);
        $row = $stmt->fetch();
        $data = $row ? (json_decode((string) $row['data_json'], true) ?: []) : [];

        return [
            'lastTriggeredAt' => $data['lastTriggeredAt'] ?? null,
            'triggeredBy' => $data['triggeredBy'] ?? null,
            'status' => $data['status'] ?? 'idle',
            'notes' => $data['notes'] ?? '',
            'liveState' => $this->status(),
            'webhookConfigured' => $this->enabled(),
            'updatedAt' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @return array{result: string, message: string, deploy: array}
     */
    public function request(string $triggeredBy = 'admin', string $notes = ''): array
    {
        $now = Bootstrap::nowIso();
        $payload = [
            'triggeredBy' => $triggeredBy,
            'notes' => trim($notes),
            'at' => $now,
        ];

        // If no external webhook is configured, record the request gracefully (dev/local mode)
        if (!$this->enabled()) {
            $this->saveDeployGlobal([
                'lastTriggeredAt' => $now,
                'triggeredBy' => $triggeredBy,
                'status' => 'success',
                'notes' => trim($notes),
            ]);
            @touch($this->lastStartFile(), time());
            @unlink($this->pendingFile());

            return [
                'result' => self::STARTED,
                'message' => 'Build request recorded (configure BUILD_WEBHOOK_URL in .env to dispatch to an external CI/CD pipeline).',
                'deploy' => $this->getDeployGlobal(),
            ];
        }

        // Write latest-wins pending request (overwrites any previous queued request)
        file_put_contents($this->pendingFile(), json_encode($payload, JSON_UNESCAPED_SLASHES));

        $result = $this->processPending();
        $message = match ($result) {
            self::STARTED => 'Build triggered successfully on remote deployment webhook.',
            self::QUEUED => 'A deployment is already running; this publish request is queued (latest wins).',
            self::IDLE => 'No pending publish request.',
            default => 'Failed to dispatch deployment webhook. It remains queued for retry.',
        };

        return [
            'result' => $result,
            'message' => $message,
            'deploy' => $this->getDeployGlobal(),
        ];
    }

    public function processPending(): string
    {
        if (!is_file($this->pendingFile())) {
            return self::IDLE;
        }

        $fp = @fopen($this->lockFile(), 'c+');
        if ($fp === false) {
            return self::QUEUED;
        }

        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return self::QUEUED;
        }

        try {
            if (!is_file($this->pendingFile())) {
                return self::IDLE;
            }
            if ($this->deployRunning()) {
                return self::QUEUED;
            }

            $pending = json_decode((string) @file_get_contents($this->pendingFile()), true) ?: [];
            $startedAt = time();
            @unlink($this->pendingFile());

            $ok = $this->dispatchWebhook($pending);
            $triggeredBy = (string) ($pending['triggeredBy'] ?? 'admin');
            $notes = (string) ($pending['notes'] ?? '');

            if (!$ok) {
                file_put_contents($this->pendingFile(), json_encode($pending, JSON_UNESCAPED_SLASHES));
                $this->saveDeployGlobal([
                    'lastTriggeredAt' => Bootstrap::nowIso(),
                    'triggeredBy' => $triggeredBy,
                    'status' => 'error',
                    'notes' => $notes,
                ]);
                return self::FAILED;
            }

            @touch($this->lastStartFile(), $startedAt);
            $this->saveDeployGlobal([
                'lastTriggeredAt' => Bootstrap::nowIso(),
                'triggeredBy' => $triggeredBy,
                'status' => 'success',
                'notes' => $notes,
            ]);
            return self::STARTED;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function deployRunning(): bool
    {
        $url = $this->webhookUrl();
        if ($url === null || !str_contains($url, 'api.bitbucket.org') || !function_exists('curl_init')) {
            return false;
        }

        $token = $this->webhookToken();
        $ch = curl_init(rtrim($url, '/') . '/?sort=-created_on&pagelen=10');
        $headers = ['Accept: application/json'];
        if ($token) {
            $headers[] = "Authorization: Bearer {$token}";
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $status < 200 || $status >= 300) {
            return true; // Fail safe: avoid launching overlapping Bitbucket deploys
        }

        $data = json_decode((string) $raw, true);
        foreach (($data['values'] ?? []) as $pipeline) {
            $state = (string) ($pipeline['state']['name'] ?? '');
            $stage = (string) ($pipeline['state']['stage']['name'] ?? '');
            if ($state === 'PENDING' || ($state === 'IN_PROGRESS' && !in_array($stage, ['HALTED', 'PAUSED'], true))) {
                return true;
            }
        }
        return false;
    }

    private function dispatchWebhook(array $pending): bool
    {
        $url = $this->webhookUrl();
        if ($url === null || !function_exists('curl_init')) {
            return false;
        }

        $token = $this->webhookToken();
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: MicroCMS-PHP/1.0'];
        if ($token) {
            $headers[] = "Authorization: Bearer {$token}";
        }

        if (str_contains($url, 'api.bitbucket.org')) {
            $body = [
                'target' => [
                    'type' => 'pipeline_ref_target',
                    'ref_type' => 'branch',
                    'ref_name' => Bootstrap::env('SITE_BUILD_BRANCH', 'main') ?: 'main',
                    'selector' => [
                        'type' => 'custom',
                        'pattern' => Bootstrap::env('SITE_BUILD_PIPELINE', 'publish') ?: 'publish',
                    ],
                ],
            ];
        } elseif (str_contains($url, 'api.github.com')) {
            $headers[] = 'Accept: application/vnd.github+json';
            $body = [
                'event_type' => 'cms-publish',
                'client_payload' => [
                    'triggeredBy' => $pending['triggeredBy'] ?? 'admin',
                    'notes' => $pending['notes'] ?? '',
                    'timestamp' => $pending['at'] ?? Bootstrap::nowIso(),
                ],
            ];
        } else {
            $body = [
                'event' => 'site.rebuild',
                'triggeredBy' => $pending['triggeredBy'] ?? 'admin',
                'notes' => $pending['notes'] ?? '',
                'timestamp' => $pending['at'] ?? Bootstrap::nowIso(),
            ];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
        ]);
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $res !== false && $status >= 200 && $status < 300;
    }

    private function saveDeployGlobal(array $data): void
    {
        $now = Bootstrap::nowIso();
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $exists = $this->db->pdo()->prepare('SELECT slug FROM globals WHERE slug = :slug');
        $exists->execute([':slug' => 'deploy']);
        if ($exists->fetch()) {
            $stmt = $this->db->pdo()->prepare('UPDATE globals SET data_json = :data, updated_at = :updated WHERE slug = :slug');
        } else {
            $stmt = $this->db->pdo()->prepare('INSERT INTO globals (slug, data_json, updated_at) VALUES (:slug, :data, :updated)');
        }
        $stmt->execute([':slug' => 'deploy', ':data' => $json, ':updated' => $now]);
    }

    private function stateDir(): string
    {
        $dir = Bootstrap::dataDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }
}
