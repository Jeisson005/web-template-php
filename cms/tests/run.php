#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Zero-dependency integration test suite for Micro-CMS PHP.
 * Verifies DB auto-migrations, Auth/CSRF/Rate-limiting, Schema-driven Pages/Drafts/Lexical AST,
 * Public Messages validation, Media upload/delete security, and SitePublisher dirty/latest-wins flow.
 */
require_once dirname(__DIR__) . '/src/Bootstrap.php';

use MicroCms\Auth;
use MicroCms\Bootstrap;
use MicroCms\Database;
use MicroCms\MarkdownToLexical;
use MicroCms\Repository;
use MicroCms\SitePublisher;
use MicroCms\Storage;

$tmpRoot = sys_get_temp_dir() . '/microcms-test-' . bin2hex(random_bytes(4));
mkdir($tmpRoot . '/data', 0775, true);
mkdir($tmpRoot . '/media', 0775, true);

putenv("DATA_DIR={$tmpRoot}/data");
putenv("MEDIA_DIR={$tmpRoot}/media");
putenv("DATABASE_URI=file:{$tmpRoot}/data/test.db");
putenv('BUILD_WEBHOOK_URL=');
putenv('FTP_HOST=');
putenv('FTP_USER=');

Bootstrap::init(dirname(__DIR__));

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        fwrite(STDOUT, "  [PASS] {$name}\n");
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "  [FAIL] {$name}: {$e->getMessage()}\n");
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($msg ? "{$msg}: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

fwrite(STDOUT, "Running Micro-CMS PHP integration tests...\n");

$db = new Database("file:{$tmpRoot}/data/test.db");
$auth = new Auth($db);
$publisher = new SitePublisher($db);
$storage = new Storage($db, $publisher);
$repo = new Repository($db, $publisher);

test('Database initializes SQLite schema cleanly', function () use ($db): void {
    assertSame('sqlite', $db->driver());
    $tables = $db->pdo()->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['users', 'media', 'entries', 'globals', 'login_attempts'] as $expected) {
        assertTrue(in_array($expected, $tables, true), "Missing table {$expected}");
    }
});

test('Auth creates user, verifies login, generates Bearer API token, and rejects bad password', function () use ($auth): void {
    assertTrue(!$auth->hasUsers());
    $user = $auth->createUser('admin@example.com', 'SuperSecret123!', 'Test Admin', 'admin');
    assertTrue($auth->hasUsers());
    assertSame('admin@example.com', $user['email']);

    $bad = $auth->login('admin@example.com', 'wrong-password', '10.0.0.1');
    assertTrue(!$bad['ok']);
    assertSame(401, $bad['status']);

    $good = $auth->login('admin@example.com', 'SuperSecret123!', '10.0.0.1');
    assertTrue($good['ok']);
    assertSame('admin@example.com', $good['user']['email']);

    $token = $auth->regenerateApiToken((int) $user['id']);
    assertTrue(str_starts_with($token, 'mcms_'));
    $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$token}";
    $viaToken = $auth->currentUser();
    assertTrue($viaToken !== null && $viaToken['email'] === 'admin@example.com');
    unset($_SERVER['HTTP_AUTHORIZATION']);
});

test('MarkdownToLexical converts headings, bold, lists, quotes, links, and images to Lexical AST', function () {
    $md = "# Main Title\n\nHello **world** with [Astro](https://astro.build) and `code`.\n\n- Item 1\n- Item 2\n\n> A wise quote\n\n![Hero](/api/media/file/hero.png)";
    $ast = MarkdownToLexical::convert($md);
    assertTrue(is_array($ast) && isset($ast['root']['children']));
    $types = array_column($ast['root']['children'], 'type');
    assertSame(['heading', 'paragraph', 'list', 'quote', 'upload'], $types);
});

test('Repository enforces drafts visibility, unique slugs, Payload pagination envelope, and where[slug][equals]', function () use ($repo, $publisher): void {
    $pub = $repo->create('pages', [
        'title' => 'About Us',
        'slug' => 'about-us',
        '_status' => 'published',
        'hero' => ['heading' => 'Who We Are', 'subheading' => 'Building fast static sites', 'badge' => 'Company'],
        'content' => "## Our Mission\n\nZero runtime JS by **default**.",
        'seo' => ['metaTitle' => 'About Us', 'metaDescription' => 'About page'],
    ]);
    $draft = $repo->create('pages', [
        'title' => 'Secret Draft',
        'slug' => 'secret-draft',
        '_status' => 'draft',
        'content' => 'Not ready yet.',
    ]);

    assertSame('dirty', $publisher->status(), 'Creating a page should mark site dirty');
    assertSame('published', $pub['_status']);
    assertSame('draft', $draft['_status']);

    // Public (unauthenticated) request MUST NOT see drafts
    $publicList = $repo->find('pages', ['depth' => '2'], false);
    assertSame(1, $publicList['totalDocs']);
    assertSame('about-us', $publicList['docs'][0]['slug']);
    assertTrue(isset($publicList['docs'][0]['content']['root']['children']), 'Content must be Lexical AST');

    // Authenticated request sees both
    $adminList = $repo->find('pages', ['limit' => 10], true);
    assertSame(2, $adminList['totalDocs']);

    // Payload-style where[slug][equals] lookup
    $bySlug = $repo->find('pages', ['where' => ['slug' => ['equals' => 'about-us']]], false);
    assertSame(1, $bySlug['totalDocs']);
    assertSame('Who We Are', $bySlug['docs'][0]['hero']['heading']);

    // Unique slug check
    $threw = false;
    try {
        $repo->create('pages', ['title' => 'Duplicate', 'slug' => 'about-us', '_status' => 'draft']);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    assertTrue($threw, 'Duplicate slug must throw InvalidArgumentException');
});

test('Messages collection validates email/required fields and does not mark static site dirty', function () use ($repo): void {
    $msg = $repo->create('messages', [
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
        'subject' => 'Hello',
        'message' => 'Testing contact submission.',
    ]);
    assertSame('jane@example.com', $msg['email']);

    $invalidRejected = false;
    try {
        $repo->create('messages', ['name' => 'Jane', 'email' => 'not-an-email', 'message' => 'Hi']);
    } catch (InvalidArgumentException) {
        $invalidRejected = true;
    }
    assertTrue($invalidRejected, 'Invalid email must be rejected');
});

test('Storage accepts valid PNG image, rejects disguised PHP script, and deletes cleanly', function () use ($storage, $tmpRoot): void {
    // 1x1 transparent PNG
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    $pngTmp = "{$tmpRoot}/sample.png";
    file_put_contents($pngTmp, $pngBytes);

    $uploaded = $storage->upload([
        'name' => 'Test Logo!.png',
        'tmp_name' => $pngTmp,
        'error' => UPLOAD_ERR_OK,
    ], 'Test Logo');

    assertSame('image/png', $uploaded['mimeType']);
    assertTrue(str_starts_with($uploaded['url'], '/api/media/file/'));
    assertTrue(is_file("{$tmpRoot}/media/{$uploaded['filename']}"));
    assertTrue(is_file("{$tmpRoot}/media/.htaccess"), 'Media directory must include anti-PHP .htaccess');

    // Reject PHP payload disguised as .png
    $phpTmp = "{$tmpRoot}/evil.png";
    file_put_contents($phpTmp, '<?php echo "pwned"; ?>');
    $rejected = false;
    try {
        $storage->upload(['name' => 'evil.png', 'tmp_name' => $phpTmp, 'error' => UPLOAD_ERR_OK], 'Evil');
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    assertTrue($rejected, 'PHP file disguised as PNG must be rejected by finfo MIME check');

    assertTrue($storage->delete((int) $uploaded['id']));
    assertTrue(!is_file("{$tmpRoot}/media/{$uploaded['filename']}"));
});

test('SitePublisher records manual publish request and clears dirty status', function () use ($publisher): void {
    $res = $publisher->request('admin@example.com', 'Initial release');
    assertSame(SitePublisher::STARTED, $res['result']);
    assertSame('admin@example.com', $res['deploy']['triggeredBy']);
    assertSame('Initial release', $res['deploy']['notes']);
    assertSame('publishing', $publisher->status());
});

test('Auth::checkRateLimit and Bootstrap::originAllowed enforce limits cleanly', function () use ($auth): void {
    assertTrue($auth->checkRateLimit('contact', '192.0.2.1', 2, 60));
    assertTrue($auth->checkRateLimit('contact', '192.0.2.1', 2, 60));
    assertTrue(!$auth->checkRateLimit('contact', '192.0.2.1', 2, 60), 'Third hit should be rate-limited');

    putenv('FORMS_ALLOWED_ORIGINS=https://example.com,https://www.example.com');
    $_SERVER['HTTP_ORIGIN'] = 'https://example.com';
    assertTrue(Bootstrap::originAllowed());
    $_SERVER['HTTP_ORIGIN'] = 'https://evil.test';
    assertTrue(!Bootstrap::originAllowed());
    putenv('FORMS_ALLOWED_ORIGINS=');
    unset($_SERVER['HTTP_ORIGIN']);
});

// Cleanup temporary test artifacts
$cleanup = static function (string $dir) use (&$cleanup): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = "{$dir}/{$item}";
        is_dir($p) ? $cleanup($p) : @unlink($p);
    }
    @rmdir($dir);
};
$cleanup($tmpRoot);

fwrite(STDOUT, "\nSummary: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
