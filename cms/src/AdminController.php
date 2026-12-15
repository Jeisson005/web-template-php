<?php

declare(strict_types=1);

namespace MicroCms;

use Throwable;

/**
 * Schema-driven Admin Panel Controller (/admin/*)
 */
final class AdminController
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
        $this->auth->startSession();
        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $s): bool => $s !== ''));
        array_shift($segments); // drop 'admin'

        $section = $segments[0] ?? '';
        $sub = $segments[1] ?? null;
        $idOrAction = $segments[2] ?? null;

        // First-run setup flow
        if (!$this->auth->hasUsers()) {
            if ($section !== 'setup') {
                $this->redirect('/admin/setup');
            }
            $this->handleSetup($method);
        }

        if ($section === 'setup') {
            $this->redirect('/admin/login');
        }

        if ($section === 'login') {
            $this->handleLogin($method);
        }

        if ($section === 'logout' && $method === 'POST') {
            $this->assertCsrf();
            $this->auth->logout();
            $this->redirect('/admin/login');
        }

        $user = $this->auth->currentUser();
        if ($user === null) {
            $this->redirect('/admin/login');
        }

        if ($section === '') {
            $this->renderDashboard($user);
        }

        if ($section === 'globals' && $sub === 'deploy') {
            $this->handleDeployGlobal($method, $user);
        }

        if ($section === 'collections' && $sub === 'media') {
            $this->handleMedia($method, $idOrAction, $user);
        }

        if ($section === 'collections' && $sub === 'users') {
            $this->handleUsers($method, $idOrAction, $user);
        }

        if ($section === 'collections' && $sub !== null && $this->repo->getCollectionConfig($sub) !== null) {
            $this->handleCollection($sub, $method, $idOrAction, $user);
        }

        http_response_code(404);
        echo Views::renderLayout('Not Found', '', $user, $this->auth->csrfToken(), $this->publisher->status(), '<div class="card"><p>Admin page not found.</p><a class="btn btn-ghost" href="/admin">Back to Dashboard</a></div>');
        exit;
    }

    private function handleSetup(string $method): never
    {
        $error = null;
        if ($method === 'POST') {
            if (!$this->auth->verifyCsrf($_POST['_csrf'] ?? null)) {
                $error = 'Invalid security token. Please try again.';
            } else {
                try {
                    $email = (string) ($_POST['email'] ?? '');
                    $password = (string) ($_POST['password'] ?? '');
                    $name = (string) ($_POST['name'] ?? 'Administrator');
                    $this->auth->createUser($email, $password, $name, 'admin');
                    $this->auth->login($email, $password, (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
                    $this->flash('success', 'Admin account created. Welcome to your CMS!');
                    $this->redirect('/admin');
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }
        echo Views::renderAuthPage('Initial Setup', 'Create the first administrator account for your CMS.', '/admin/setup', $this->auth->csrfToken(), $error, true);
        exit;
    }

    private function handleLogin(string $method): never
    {
        if ($this->auth->currentUser() !== null) {
            $this->redirect('/admin');
        }
        $error = null;
        if ($method === 'POST') {
            if (!$this->auth->verifyCsrf($_POST['_csrf'] ?? null)) {
                $error = 'Invalid security token. Please refresh and try again.';
            } else {
                $res = $this->auth->login(
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['password'] ?? ''),
                    (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')
                );
                if ($res['ok']) {
                    $this->redirect('/admin');
                }
                $error = $res['error'] ?? 'Login failed.';
            }
        }
        echo Views::renderAuthPage('Sign In', 'Authenticate to manage pages, media, and deployments.', '/admin/login', $this->auth->csrfToken(), $error, false);
        exit;
    }

    private function renderDashboard(array $user): never
    {
        $cards = '';
        foreach ($this->repo->allCollections() as $slug => $cfg) {
            $count = $this->repo->countCollection($slug);
            $cards .= '<a class="stat-card" href="/admin/collections/' . Views::e($slug) . '">'
                . '<span class="stat-label">' . Views::e($cfg['label'] ?? ucfirst($slug)) . '</span>'
                . '<span class="stat-num">' . $count . '</span>'
                . '<span class="stat-label">' . Views::e($cfg['description'] ?? '') . '</span>'
                . '</a>';
        }
        $mediaCount = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn();
        $userCount = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();

        $cards .= '<a class="stat-card" href="/admin/collections/media"><span class="stat-label">Media Assets</span><span class="stat-num">' . $mediaCount . '</span><span class="stat-label">Storage driver: ' . Views::e($this->storage->activeDriver()) . '</span></a>';
        $cards .= '<a class="stat-card" href="/admin/collections/users"><span class="stat-label">Users</span><span class="stat-num">' . $userCount . '</span><span class="stat-label">Database: ' . Views::e($this->db->driver()) . '</span></a>';

        $deploy = $this->publisher->getDeployGlobal();
        $html = '<div class="stack">'
            . '<div class="grid">' . $cards . '</div>'
            . '<div class="card stack">'
            . '<div class="row"><h2 style="margin:0;font-size:1rem;">Quick Actions & System Info</h2>'
            . '<a class="btn btn-primary btn-sm" href="/admin/collections/pages/create">+ New Page</a></div>'
            . '<div class="row" style="font-size:.85rem;color:var(--muted);">'
            . '<span>Engine: <strong style="color:var(--text);">Micro-CMS PHP ' . Views::e(PHP_VERSION) . '</strong></span>'
            . '<span>Database: <strong style="color:var(--text);">' . Views::e($this->db->driver()) . '</strong></span>'
            . '<span>Last Publish: <strong style="color:var(--text);">' . Views::e($deploy['lastTriggeredAt'] ?: 'Never') . '</strong></span>'
            . '<span>API Health: <a href="/api/health" target="_blank">/api/health</a></span>'
            . '</div></div></div>';

        $this->render('Dashboard', 'dashboard', $user, $html);
    }

    private function handleCollection(string $slug, string $method, ?string $idOrAction, array $user): never
    {
        $cfg = $this->repo->getCollectionConfig($slug);
        assert($cfg !== null);
        $label = (string) ($cfg['label'] ?? ucfirst($slug));
        $singular = (string) ($cfg['singular'] ?? $label);

        if ($idOrAction === 'create') {
            if ($method === 'POST') {
                $this->assertCsrf();
                try {
                    $doc = $this->repo->create($slug, $this->extractFormInput($cfg, $_POST));
                    $this->flash('success', "{$singular} created successfully.");
                    $this->redirect("/admin/collections/{$slug}/{$doc['id']}");
                } catch (Throwable $e) {
                    $this->flash('error', $e->getMessage());
                    $this->redirect("/admin/collections/{$slug}/create");
                }
            }
            $html = $this->renderEntryForm($slug, $cfg, null, "/admin/collections/{$slug}/create");
            $this->render("New {$singular}", "col:{$slug}", $user, $html);
        }

        if ($idOrAction !== null && ctype_digit($idOrAction)) {
            $id = (int) $idOrAction;
            if ($method === 'POST') {
                $this->assertCsrf();
                if (($_POST['_action'] ?? '') === 'delete') {
                    $this->repo->delete($slug, $id);
                    $this->flash('success', "{$singular} deleted.");
                    $this->redirect("/admin/collections/{$slug}");
                }
                try {
                    $this->repo->update($slug, $id, $this->extractFormInput($cfg, $_POST));
                    $this->flash('success', "{$singular} saved.");
                    $this->redirect("/admin/collections/{$slug}/{$id}");
                } catch (Throwable $e) {
                    $this->flash('error', $e->getMessage());
                    $this->redirect("/admin/collections/{$slug}/{$id}");
                }
            }

            $doc = $this->repo->findById($slug, $id, true);
            if ($doc === null) {
                $this->flash('error', "{$singular} not found.");
                $this->redirect("/admin/collections/{$slug}");
            }
            $html = $this->renderEntryForm($slug, $cfg, $doc, "/admin/collections/{$slug}/{$id}");
            $this->render("Edit {$singular}", "col:{$slug}", $user, $html);
        }

        // Collection listing
        $search = trim((string) ($_GET['search'] ?? ''));
        $statusFilter = (string) ($_GET['status'] ?? '');
        $query = ['limit' => 50, 'page' => (int) ($_GET['page'] ?? 1), 'search' => $search];
        if ($statusFilter !== '' && in_array($statusFilter, ['draft', 'published'], true)) {
            $query['where'] = ['_status' => ['equals' => $statusFilter]];
        }
        $list = $this->repo->find($slug, $query, true);
        $columns = $cfg['columns'] ?? ['id', 'createdAt'];

        $headers = '';
        foreach ($columns as $col) {
            $headers .= '<th>' . Views::e($col) . '</th>';
        }
        $headers .= '<th>Actions</th>';

        $rowsHtml = '';
        foreach ($list['docs'] as $doc) {
            $rowsHtml .= '<tr>';
            foreach ($columns as $col) {
                $val = $doc[$col] ?? '';
                if ($col === '_status') {
                    $pill = $val === 'published' ? 'pill-ok' : 'pill-muted';
                    $cell = '<span class="pill ' . $pill . '">' . Views::e($val) . '</span>';
                } elseif ($col === ($cfg['titleField'] ?? 'title')) {
                    $cell = '<a href="/admin/collections/' . Views::e($slug) . '/' . (int) $doc['id'] . '"><strong>' . Views::e($val ?: ('#' . $doc['id'])) . '</strong></a>';
                } else {
                    $cell = Views::e(is_scalar($val) ? $val : json_encode($val));
                }
                $rowsHtml .= '<td>' . $cell . '</td>';
            }
            $rowsHtml .= '<td><a class="btn btn-ghost btn-sm" href="/admin/collections/' . Views::e($slug) . '/' . (int) $doc['id'] . '">Edit</a></td></tr>';
        }

        if ($rowsHtml === '') {
            $rowsHtml = '<tr><td colspan="' . (count($columns) + 1) . '" style="text-align:center;color:var(--muted);padding:32px;">No entries found.</td></tr>';
        }

        $filterBar = '<form method="GET" class="row" style="gap:8px;">'
            . '<input type="search" name="search" value="' . Views::e($search) . '" placeholder="Search ' . Views::e(strtolower($label)) . '..." style="max-width:260px;" />';
        if (!empty($cfg['drafts'])) {
            $filterBar .= '<select name="status" style="max-width:160px;">'
                . '<option value="">All statuses</option>'
                . '<option value="published"' . ($statusFilter === 'published' ? ' selected' : '') . '>Published</option>'
                . '<option value="draft"' . ($statusFilter === 'draft' ? ' selected' : '') . '>Draft</option>'
                . '</select>';
        }
        $filterBar .= '<button class="btn btn-ghost btn-sm" type="submit">Filter</button></form>';

        $html = '<div class="card stack">'
            . '<div class="row">' . $filterBar
            . '<a class="btn btn-primary btn-sm" href="/admin/collections/' . Views::e($slug) . '/create">+ New ' . Views::e($singular) . '</a></div>'
            . '<div class="table-wrap"><table><thead><tr>' . $headers . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table></div>'
            . '</div>';

        $this->render($label, "col:{$slug}", $user, $html);
    }

    private function handleMedia(string $method, ?string $id, array $user): never
    {
        if ($method === 'POST') {
            $this->assertCsrf();
            if ($id !== null && ctype_digit($id) && ($_POST['_action'] ?? '') === 'delete') {
                $this->storage->delete((int) $id);
                $this->flash('success', 'Media deleted.');
                $this->redirect('/admin/collections/media');
            }
            try {
                if (empty($_FILES['file'])) {
                    throw new \RuntimeException('Please choose a file to upload.');
                }
                $this->storage->upload($_FILES['file'], (string) ($_POST['alt'] ?? ''));
                $this->flash('success', 'Media asset uploaded.');
            } catch (Throwable $e) {
                $this->flash('error', $e->getMessage());
            }
            $this->redirect('/admin/collections/media');
        }

        $csrf = $this->auth->csrfToken();
        $list = $this->storage->listMedia((int) ($_GET['page'] ?? 1), 48);

        $cards = '';
        foreach ($list['docs'] as $item) {
            $isImg = str_starts_with((string) $item['mimeType'], 'image/');
            $thumb = $isImg
                ? '<img src="' . Views::e($item['url']) . '" alt="' . Views::e($item['alt']) . '" loading="lazy" />'
                : '<span class="pill pill-muted">' . Views::e($item['mimeType']) . '</span>';
            $cards .= '<div class="media-card">'
                . '<div class="media-thumb">' . $thumb . '</div>'
                . '<div class="media-body">'
                . '<strong>' . Views::e($item['alt']) . '</strong>'
                . '<span style="color:var(--muted);word-break:break-all;">' . Views::e($item['filename']) . '</span>'
                . '<div class="row">'
                . '<button type="button" class="btn btn-ghost btn-sm" data-copy="' . Views::e($item['url']) . '">Copy URL</button>'
                . '<form method="POST" action="/admin/collections/media/' . (int) $item['id'] . '" onsubmit="return confirm(\'Delete this media file?\')">'
                . '<input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" />'
                . '<input type="hidden" name="_action" value="delete" />'
                . '<button type="submit" class="btn btn-danger btn-sm">Delete</button>'
                . '</form></div></div></div>';
        }
        if ($cards === '') {
            $cards = '<p style="color:var(--muted);">No media files uploaded yet.</p>';
        }

        $uploadForm = '<div class="card stack">'
            . '<h2 style="margin:0;font-size:1rem;">Upload Media (Driver: ' . Views::e($this->storage->activeDriver()) . ')</h2>'
            . '<form method="POST" action="/admin/collections/media" enctype="multipart/form-data" class="row" style="align-items:flex-end;">'
            . '<input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" />'
            . '<div class="field" style="flex:1;min-width:200px;"><label>File (JPG, PNG, WebP, GIF, AVIF, PDF, MP4, WebM)</label><input type="file" name="file" required /></div>'
            . '<div class="field" style="flex:1;min-width:200px;"><label>Alt Text *</label><input type="text" name="alt" required placeholder="Descriptive alt text" /></div>'
            . '<button type="submit" class="btn btn-primary">Upload</button>'
            . '</form></div>';

        $html = '<div class="stack">' . $uploadForm . '<div class="media-grid">' . $cards . '</div></div>';
        $this->render('Media Library', 'col:media', $user, $html);
    }

    private function handleUsers(string $method, ?string $id, array $user): never
    {
        if ($method === 'POST') {
            $this->assertCsrf();
            $action = (string) ($_POST['_action'] ?? 'create');
            try {
                if ($action === 'delete' && $id !== null && ctype_digit($id)) {
                    $this->auth->deleteUser((int) $id, (int) $user['id']);
                    $this->flash('success', 'User deleted.');
                } elseif ($action === 'token' && $id !== null && ctype_digit($id)) {
                    $token = $this->auth->regenerateApiToken((int) $id);
                    $_SESSION['new_api_token'] = $token;
                    $this->flash('success', 'New API token generated. Copy it now — it will only be shown once.');
                } else {
                    $this->auth->createUser(
                        (string) ($_POST['email'] ?? ''),
                        (string) ($_POST['password'] ?? ''),
                        (string) ($_POST['name'] ?? ''),
                        (string) ($_POST['role'] ?? 'admin')
                    );
                    $this->flash('success', 'User created.');
                }
            } catch (Throwable $e) {
                $this->flash('error', $e->getMessage());
            }
            $this->redirect('/admin/collections/users');
        }

        $csrf = $this->auth->csrfToken();
        $tokenBanner = '';
        if (!empty($_SESSION['new_api_token'])) {
            $tok = (string) $_SESSION['new_api_token'];
            unset($_SESSION['new_api_token']);
            $tokenBanner = '<div class="card stack"><strong style="font-size:.9rem;">Generated Bearer API Token (copy once):</strong><div class="token-box">' . Views::e($tok) . '</div><small style="color:var(--muted);">Use header: <code>Authorization: Bearer ' . Views::e($tok) . '</code></small></div>';
        }

        $rows = '';
        foreach ($this->auth->listUsers() as $u) {
            $rows .= '<tr>'
                . '<td><strong>' . Views::e($u['email']) . '</strong></td>'
                . '<td>' . Views::e($u['name']) . '</td>'
                . '<td><span class="pill pill-muted">' . Views::e($u['role']) . '</span></td>'
                . '<td>' . (!empty($u['hasApiToken']) ? '<span class="pill pill-ok">Active</span>' : '<span class="pill pill-muted">None</span>') . '</td>'
                . '<td class="row" style="justify-content:flex-start;">'
                . '<form method="POST" action="/admin/collections/users/' . (int) $u['id'] . '"><input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" /><input type="hidden" name="_action" value="token" /><button class="btn btn-ghost btn-sm" type="submit">Generate API Token</button></form>';
            if ((int) $u['id'] !== (int) $user['id']) {
                $rows .= '<form method="POST" action="/admin/collections/users/' . (int) $u['id'] . '" onsubmit="return confirm(\'Delete user?\')"><input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" /><input type="hidden" name="_action" value="delete" /><button class="btn btn-danger btn-sm" type="submit">Delete</button></form>';
            }
            $rows .= '</td></tr>';
        }

        $createCard = '<div class="card stack"><h2 style="margin:0;font-size:1rem;">Add User</h2>'
            . '<form method="POST" action="/admin/collections/users" class="row" style="align-items:flex-end;">'
            . '<input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" />'
            . '<div class="field" style="flex:1;min-width:170px;"><label>Name</label><input type="text" name="name" placeholder="Editor Name" /></div>'
            . '<div class="field" style="flex:1;min-width:190px;"><label>Email *</label><input type="email" name="email" required placeholder="editor@example.com" /></div>'
            . '<div class="field" style="flex:1;min-width:160px;"><label>Password (min 8) *</label><input type="password" name="password" required minlength="8" /></div>'
            . '<div class="field" style="width:120px;"><label>Role</label><select name="role"><option value="admin">Admin</option><option value="editor">Editor</option></select></div>'
            . '<button type="submit" class="btn btn-primary">Create</button>'
            . '</form></div>';

        $html = '<div class="stack">' . $tokenBanner . $createCard
            . '<div class="card table-wrap"><table><thead><tr><th>Email</th><th>Name</th><th>Role</th><th>API Token</th><th>Actions</th></tr></thead><tbody>' . $rows . '</tbody></table></div></div>';

        $this->render('Users', 'col:users', $user, $html);
    }

    private function handleDeployGlobal(string $method, array $user): never
    {
        if ($method === 'POST') {
            $this->assertCsrf();
            $notes = (string) ($_POST['notes'] ?? '');
            $res = $this->publisher->request((string) $user['email'], $notes);
            $this->flash($res['result'] === SitePublisher::FAILED ? 'error' : 'success', $res['message']);
            $redirectTo = (string) ($_POST['_redirect'] ?? '/admin/globals/deploy');
            if (!str_starts_with($redirectTo, '/admin')) {
                $redirectTo = '/admin/globals/deploy';
            }
            $this->redirect($redirectTo);
        }

        $deploy = $this->publisher->getDeployGlobal();
        $csrf = $this->auth->csrfToken();
        $webhookBadge = $deploy['webhookConfigured']
            ? '<span class="pill pill-ok">BUILD_WEBHOOK_URL configured</span>'
            : '<span class="pill pill-warn">Local mode (BUILD_WEBHOOK_URL not set)</span>';

        $html = '<div class="card stack">'
            . '<div class="row"><h2 style="margin:0;font-size:1rem;">Global Static Rebuild</h2>' . $webhookBadge . '</div>'
            . '<p style="margin:0;color:var(--muted);font-size:.9rem;">Content edits never trigger per-document builds. Press <strong>Publish Site</strong> when ready to batch-compile and deploy your Astro frontend (latest-wins queue).</p>'
            . '<div class="grid">'
            . '<div class="group-box"><span class="stat-label">Last Rebuild Requested</span><strong>' . Views::e($deploy['lastTriggeredAt'] ?: 'Never') . '</strong></div>'
            . '<div class="group-box"><span class="stat-label">Triggered By</span><strong>' . Views::e($deploy['triggeredBy'] ?: '—') . '</strong></div>'
            . '<div class="group-box"><span class="stat-label">Last Status</span><strong>' . Views::e($deploy['status']) . ' (' . Views::e($deploy['liveState']) . ')</strong></div>'
            . '</div>'
            . '<form method="POST" action="/admin/globals/deploy" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" />'
            . '<div class="field"><label for="notes">Deployment Notes (optional)</label><textarea id="notes" name="notes" placeholder="Summary of content changes included in this release...">' . Views::e($deploy['notes']) . '</textarea></div>'
            . '<div><button type="submit" class="btn btn-primary">Trigger Global Rebuild</button></div>'
            . '</form></div>';

        $this->render('Deployment / Rebuild Site', 'global:deploy', $user, $html);
    }

    private function renderEntryForm(string $slug, array $cfg, ?array $doc, string $action): string
    {
        $csrf = $this->auth->csrfToken();
        $fieldsHtml = '';

        if (!empty($cfg['drafts'])) {
            $status = $doc['_status'] ?? 'published';
            $fieldsHtml .= '<div class="field"><label for="_status">Publication Status</label>'
                . '<select id="_status" name="_status">'
                . '<option value="published"' . ($status === 'published' ? ' selected' : '') . '>Published (visible to Astro SSG)</option>'
                . '<option value="draft"' . ($status === 'draft' ? ' selected' : '') . '>Draft (hidden from public API)</option>'
                . '</select></div>';
        }

        foreach ($cfg['fields'] as $field) {
            $name = (string) $field['name'];
            $type = (string) ($field['type'] ?? 'text');
            $label = (string) ($field['label'] ?? ucfirst($name));
            $req = !empty($field['required']) ? ' required' : '';
            $reqMark = !empty($field['required']) ? ' *' : '';
            $placeholder = Views::e($field['placeholder'] ?? '');
            $desc = !empty($field['description']) ? '<small>' . Views::e($field['description']) . '</small>' : '';

            if ($type === 'group') {
                $groupVal = isset($doc[$name]) && is_array($doc[$name]) ? $doc[$name] : [];
                $subHtml = '';
                foreach (($field['fields'] ?? []) as $sub) {
                    $sn = (string) $sub['name'];
                    $st = (string) ($sub['type'] ?? 'text');
                    $sl = (string) ($sub['label'] ?? ucfirst($sn));
                    $sv = Views::e($groupVal[$sn] ?? '');
                    $sp = Views::e($sub['placeholder'] ?? '');
                    $inputName = "{$name}[{$sn}]";
                    $ctrl = $st === 'textarea'
                        ? '<textarea name="' . Views::e($inputName) . '" placeholder="' . $sp . '">' . $sv . '</textarea>'
                        : '<input type="text" name="' . Views::e($inputName) . '" value="' . $sv . '" placeholder="' . $sp . '" />';
                    $subHtml .= '<div class="field"><label>' . Views::e($sl) . '</label>' . $ctrl . '</div>';
                }
                $fieldsHtml .= '<div class="group-box"><p class="group-title">' . Views::e($label) . '</p>' . $subHtml . '</div>';
                continue;
            }

            if ($type === 'richtext') {
                $mdVal = Views::e($doc[$name . 'Markdown'] ?? (is_string($doc[$name] ?? null) ? $doc[$name] : ''));
                $editorId = "field_{$name}";
                $toolbar = '<div class="toolbar">'
                    . '<button type="button" data-target="' . $editorId . '" data-md-insert="## Heading&#10;">H2</button>'
                    . '<button type="button" data-target="' . $editorId . '" data-md-insert="**bold**">Bold</button>'
                    . '<button type="button" data-target="' . $editorId . '" data-md-insert="*italic*">Italic</button>'
                    . '<button type="button" data-target="' . $editorId . '" data-md-insert="- List item&#10;">List</button>'
                    . '<button type="button" data-target="' . $editorId . '" data-md-insert="> Quote&#10;">Quote</button>'
                    . '<button type="button" data-target="' . $editorId . '" data-md-insert="[Link text](https://example.com)">Link</button>'
                    . '<button type="button" data-target="' . $editorId . '" data-md-insert="![Alt text](/api/media/file/image.png)">Image</button>'
                    . '</div>';
                $fieldsHtml .= '<div class="field"><label for="' . $editorId . '">' . Views::e($label) . $reqMark . '</label>'
                    . $toolbar
                    . '<textarea id="' . $editorId . '" name="' . Views::e($name) . '" class="md-editor"' . $req . '>' . $mdVal . '</textarea>'
                    . $desc . '</div>';
                continue;
            }

            $val = Views::e($doc[$name] ?? '');
            if ($type === 'textarea') {
                $ctrl = '<textarea id="field_' . Views::e($name) . '" name="' . Views::e($name) . '" placeholder="' . $placeholder . '"' . $req . '>' . $val . '</textarea>';
            } elseif ($type === 'email') {
                $ctrl = '<input id="field_' . Views::e($name) . '" type="email" name="' . Views::e($name) . '" value="' . $val . '" placeholder="' . $placeholder . '"' . $req . ' />';
            } else {
                $ctrl = '<input id="field_' . Views::e($name) . '" type="text" name="' . Views::e($name) . '" value="' . $val . '" placeholder="' . $placeholder . '"' . $req . ' />';
            }

            $fieldsHtml .= '<div class="field"><label for="field_' . Views::e($name) . '">' . Views::e($label) . $reqMark . '</label>' . $ctrl . $desc . '</div>';
        }

        $deleteForm = '';
        if ($doc !== null) {
            $deleteForm = '<form method="POST" action="' . Views::e($action) . '" onsubmit="return confirm(\'Permanently delete this entry?\')" style="margin-top:16px;padding-top:16px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;">'
                . '<input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" />'
                . '<input type="hidden" name="_action" value="delete" />'
                . '<button type="submit" class="btn btn-danger btn-sm">Delete Entry</button></form>';
        }

        return '<div class="card">'
            . '<form method="POST" action="' . Views::e($action) . '" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . Views::e($csrf) . '" />'
            . $fieldsHtml
            . '<div class="row" style="padding-top:8px;">'
            . '<a class="btn btn-ghost" href="/admin/collections/' . Views::e($slug) . '">← Back</a>'
            . '<button type="submit" class="btn btn-primary">' . ($doc ? 'Save Changes' : 'Create Entry') . '</button>'
            . '</div></form>' . $deleteForm . '</div>';
    }

    private function extractFormInput(array $cfg, array $post): array
    {
        $out = [];
        if (isset($post['_status'])) {
            $out['_status'] = (string) $post['_status'];
        }
        foreach ($cfg['fields'] as $field) {
            $name = (string) $field['name'];
            if (array_key_exists($name, $post)) {
                $out[$name] = $post[$name];
            }
        }
        return $out;
    }

    private function render(string $title, string $activeNav, array $user, string $html): never
    {
        $ok = $_SESSION['flash_success'] ?? null;
        $err = $_SESSION['flash_error'] ?? null;
        unset($_SESSION['flash_success'], $_SESSION['flash_error']);

        echo Views::renderLayout($title, $activeNav, $user, $this->auth->csrfToken(), $this->publisher->status(), $html, $ok, $err);
        exit;
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION["flash_{$type}"] = $message;
    }

    private function assertCsrf(): void
    {
        if (!$this->auth->verifyCsrf($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            echo 'Invalid CSRF token. Please go back, refresh the page, and submit again.';
            exit;
        }
    }

    private function redirect(string $location): never
    {
        header("Location: {$location}", true, 302);
        exit;
    }
}
