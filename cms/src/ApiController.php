<?php

declare(strict_types=1);

namespace MicroCms;

use InvalidArgumentException;
use Throwable;

/**
 * Payload-compatible REST API Controller (/api/*)
 */
final class ApiController
{
    public function __construct(
        private readonly Database $db,
        private readonly Auth $auth,
        private readonly Repository $repo,
        private readonly Storage $storage,
        private readonly SitePublisher $publisher,
    ) {
    }

    public function handle(string $method, string $path): never
    {
        Bootstrap::applyCorsHeaders();

        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $s): bool => $s !== ''));
        // Remove leading 'api'
        array_shift($segments);

        $resource = $segments[0] ?? '';
        $sub = $segments[1] ?? null;
        $extra = $segments[2] ?? null;

        try {
            if ($resource === 'health' && $method === 'GET') {
                Bootstrap::json([
                    'status' => 'ok',
                    'engine' => 'micro-cms-php',
                    'db' => $this->db->driver(),
                    'storage' => $this->storage->activeDriver(),
                    'php' => PHP_VERSION,
                ]);
            }

            if ($resource === 'trigger-build' && $method === 'POST') {
                $user = $this->requireAuth();
                $body = Bootstrap::readJsonBody();
                $notes = (string) ($body['notes'] ?? '');
                $res = $this->publisher->request((string) $user['email'], $notes);
                $ok = $res['result'] !== SitePublisher::FAILED;
                Bootstrap::json([
                    'success' => $ok,
                    'result' => $res['result'],
                    'message' => $res['message'],
                    'deploy' => $res['deploy'],
                    'timestamp' => Bootstrap::nowIso(),
                ], $ok ? 200 : 502);
            }

            if ($resource === 'globals' && $sub === 'deploy') {
                $user = $this->requireAuth();
                if ($method === 'GET') {
                    Bootstrap::json($this->publisher->getDeployGlobal());
                }
                if ($method === 'POST' || $method === 'PATCH') {
                    $body = Bootstrap::readJsonBody();
                    $notes = (string) ($body['notes'] ?? '');
                    $res = $this->publisher->request((string) $user['email'], $notes);
                    Bootstrap::json([
                        'message' => $res['message'],
                        'result' => $res['result'],
                        'doc' => $res['deploy'],
                    ]);
                }
                $this->methodNotAllowed();
            }

            if ($resource === 'users') {
                $this->handleUsers($method, $sub);
            }

            if ($resource === 'media') {
                $this->handleMedia($method, $sub, $extra);
            }

            // Custom endpoints registered in config/endpoints.php (clean extension hook for child templates)
            $endpointsFile = Bootstrap::baseDir() . '/config/endpoints.php';
            if (is_file($endpointsFile)) {
                $customEndpoints = require $endpointsFile;
                $normalizedPath = '/' . trim($path, '/');
                if (is_array($customEndpoints)) {
                    foreach ($customEndpoints as $ep) {
                        if (
                            is_array($ep)
                            && strtoupper((string) ($ep['method'] ?? '')) === $method
                            && '/' . trim((string) ($ep['path'] ?? ''), '/') === $normalizedPath
                            && is_callable($ep['handler'] ?? null)
                        ) {
                            ($ep['handler'])([
                                'db' => $this->db,
                                'auth' => $this->auth,
                                'repo' => $this->repo,
                                'storage' => $this->storage,
                                'publisher' => $this->publisher,
                                'body' => Bootstrap::readJsonBody(),
                                'user' => $this->auth->currentUser(),
                            ]);
                            exit;
                        }
                    }
                }
            }

            // Generic schema-driven collections (pages, messages, and any custom collection in schema.php)
            if ($resource !== '' && $this->repo->getCollectionConfig($resource) !== null) {
                $this->handleCollection($resource, $method, $sub);
            }

            Bootstrap::json(['errors' => [['message' => 'Endpoint not found']]], 404);
        } catch (InvalidArgumentException $e) {
            Bootstrap::json(['errors' => [['message' => $e->getMessage()]]], 400);
        } catch (Throwable $e) {
            Bootstrap::json(['errors' => [['message' => $e->getMessage()]]], 500);
        }
    }

    private function handleUsers(string $method, ?string $sub): never
    {
        if ($sub === 'login' && $method === 'POST') {
            $body = Bootstrap::readJsonBody();
            $res = $this->auth->login(
                (string) ($body['email'] ?? ''),
                (string) ($body['password'] ?? ''),
                (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')
            );
            if (!$res['ok']) {
                Bootstrap::json(['errors' => [['message' => $res['error'] ?? 'Login failed']]], (int) ($res['status'] ?? 401));
            }
            Bootstrap::json(['message' => 'Auth passed', 'user' => $res['user']]);
        }

        if ($sub === 'logout' && $method === 'POST') {
            $this->auth->logout();
            Bootstrap::json(['message' => 'Logged out']);
        }

        if ($sub === 'me' && $method === 'GET') {
            $user = $this->auth->currentUser();
            Bootstrap::json(['user' => $user]);
        }

        // First-user creation allowed when no users exist yet; otherwise requires auth
        if ($sub === null && $method === 'POST') {
            if ($this->auth->hasUsers()) {
                $this->requireAuth();
            }
            $body = Bootstrap::readJsonBody();
            $created = $this->auth->createUser(
                (string) ($body['email'] ?? ''),
                (string) ($body['password'] ?? ''),
                (string) ($body['name'] ?? ''),
                (string) ($body['role'] ?? 'admin')
            );
            Bootstrap::json(['message' => 'User created', 'doc' => $created], 201);
        }

        $current = $this->requireAuth();

        if ($sub === null && $method === 'GET') {
            $docs = $this->auth->listUsers();
            Bootstrap::json([
                'docs' => $docs,
                'totalDocs' => count($docs),
                'limit' => count($docs) ?: 10,
                'totalPages' => 1,
                'page' => 1,
                'pagingCounter' => 1,
                'hasPrevPage' => false,
                'hasNextPage' => false,
                'prevPage' => null,
                'nextPage' => null,
            ]);
        }

        if ($sub !== null && ctype_digit($sub)) {
            $id = (int) $sub;
            if ($method === 'GET') {
                $found = $this->auth->findById($id);
                if (!$found) {
                    Bootstrap::json(['errors' => [['message' => 'User not found']]], 404);
                }
                Bootstrap::json($found);
            }
            if ($method === 'PATCH' || $method === 'PUT') {
                $updated = $this->auth->updateUser($id, Bootstrap::readJsonBody());
                Bootstrap::json(['message' => 'User updated', 'doc' => $updated]);
            }
            if ($method === 'DELETE') {
                $this->auth->deleteUser($id, (int) $current['id']);
                Bootstrap::json(['message' => 'User deleted', 'id' => $id]);
            }
        }

        $this->methodNotAllowed();
    }

    private function handleMedia(string $method, ?string $sub, ?string $extra): never
    {
        // Public binary file serving: GET/HEAD /api/media/file/<filename>
        if ($sub === 'file' && $extra !== null && ($method === 'GET' || $method === 'HEAD')) {
            $this->storage->serveLocal(rawurldecode($extra), $method === 'HEAD');
        }

        if ($sub === null && $method === 'GET') {
            $page = (int) ($_GET['page'] ?? 1);
            $limit = (int) ($_GET['limit'] ?? 24);
            Bootstrap::json($this->storage->listMedia($page, $limit));
        }

        if ($sub === null && $method === 'POST') {
            $this->requireAuth();
            if (empty($_FILES['file'])) {
                Bootstrap::json(['errors' => [['message' => 'Missing multipart file field "file"']]], 400);
            }
            $alt = (string) ($_POST['alt'] ?? '');
            $doc = $this->storage->upload($_FILES['file'], $alt);
            Bootstrap::json(['message' => 'Media uploaded', 'doc' => $doc], 201);
        }

        if ($sub !== null && ctype_digit($sub)) {
            $id = (int) $sub;
            if ($method === 'GET') {
                $doc = $this->storage->findById($id);
                if (!$doc) {
                    Bootstrap::json(['errors' => [['message' => 'Media not found']]], 404);
                }
                Bootstrap::json($doc);
            }
            if ($method === 'DELETE') {
                $this->requireAuth();
                $ok = $this->storage->delete($id);
                if (!$ok) {
                    Bootstrap::json(['errors' => [['message' => 'Media not found']]], 404);
                }
                Bootstrap::json(['message' => 'Media deleted', 'id' => $id]);
            }
        }

        $this->methodNotAllowed();
    }

    private function handleCollection(string $slug, string $method, ?string $sub): never
    {
        $config = $this->repo->getCollectionConfig($slug);
        if ($config === null) {
            Bootstrap::json(['errors' => [['message' => 'Collection not found']]], 404);
        }

        $user = $this->auth->currentUser();
        $isAuth = $user !== null;

        if ($sub === null) {
            if ($method === 'GET') {
                if (empty($config['publicRead']) && !$isAuth) {
                    Bootstrap::json(['errors' => [['message' => 'Unauthorized']]], 401);
                }
                Bootstrap::json($this->repo->find($slug, $_GET, $isAuth));
            }

            if ($method === 'POST') {
                if (empty($config['publicCreate']) && !$isAuth) {
                    Bootstrap::json(['errors' => [['message' => 'Unauthorized']]], 401);
                }
                $body = Bootstrap::readJsonBody();
                $doc = $this->repo->create($slug, $body);
                Bootstrap::json(['message' => 'Created successfully', 'doc' => $doc], 201);
            }

            $this->methodNotAllowed();
        }

        if (ctype_digit($sub)) {
            $id = (int) $sub;
            if ($method === 'GET') {
                if (empty($config['publicRead']) && !$isAuth) {
                    Bootstrap::json(['errors' => [['message' => 'Unauthorized']]], 401);
                }
                $doc = $this->repo->findById($slug, $id, $isAuth);
                if (!$doc) {
                    Bootstrap::json(['errors' => [['message' => 'Document not found']]], 404);
                }
                Bootstrap::json($doc);
            }

            if ($method === 'PATCH' || $method === 'PUT') {
                if (!$isAuth) {
                    Bootstrap::json(['errors' => [['message' => 'Unauthorized']]], 401);
                }
                $doc = $this->repo->update($slug, $id, Bootstrap::readJsonBody());
                Bootstrap::json(['message' => 'Updated successfully', 'doc' => $doc]);
            }

            if ($method === 'DELETE') {
                if (!$isAuth) {
                    Bootstrap::json(['errors' => [['message' => 'Unauthorized']]], 401);
                }
                $ok = $this->repo->delete($slug, $id);
                if (!$ok) {
                    Bootstrap::json(['errors' => [['message' => 'Document not found']]], 404);
                }
                Bootstrap::json(['message' => 'Deleted successfully', 'id' => $id]);
            }
        }

        $this->methodNotAllowed();
    }

    private function requireAuth(): array
    {
        $user = $this->auth->currentUser();
        if ($user === null) {
            Bootstrap::json(['errors' => [['message' => 'Unauthorized']]], 401);
        }
        return $user;
    }

    private function methodNotAllowed(): never
    {
        Bootstrap::json(['errors' => [['message' => 'Method not allowed']]], 405);
    }
}
