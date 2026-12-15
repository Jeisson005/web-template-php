<?php

declare(strict_types=1);

namespace MicroCms;

/**
 * Self-contained, white-label customizable Admin UI HTML renderer.
 * Zero external CDN dependencies; supports branding overrides via env vars & public/custom.css.
 */
final class Views
{
    public static function e(mixed $val): string
    {
        return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function renderAuthPage(string $title, string $subtitle, string $action, string $csrf, ?string $error, bool $isSetup = false): string
    {
        $brand = Bootstrap::schema()['branding'] ?? [];
        $brandName = self::e($brand['name'] ?? 'Web Template CMS');
        $accent = self::e($brand['accent'] ?? '#10b981');
        $logoUrl = (string) ($brand['logoUrl'] ?? '');
        $hasCustomCss = is_file(Bootstrap::baseDir() . '/public/custom.css');

        $errorHtml = $error !== null && $error !== ''
            ? '<div class="alert alert-error">' . self::e($error) . '</div>'
            : '';

        $logoHtml = $logoUrl !== ''
            ? '<img src="' . self::e($logoUrl) . '" alt="' . $brandName . '" style="height:36px;margin-bottom:12px;" />'
            : '<div class="brand-badge">' . substr($brandName, 0, 2) . '</div>';

        $nameField = $isSetup
            ? '<div class="field"><label for="name">Full Name</label><input id="name" name="name" type="text" required placeholder="Admin User" /></div>'
            : '';

        $btnLabel = $isSetup ? 'Create Admin Account' : 'Sign In';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width,initial-scale=1" />'
            . '<title>' . self::e($title) . ' · ' . $brandName . '</title>'
            . self::baseCss($accent)
            . ($hasCustomCss ? '<link rel="stylesheet" href="/custom.css" />' : '')
            . '</head><body class="auth-body">'
            . '<main class="auth-card">'
            . '<div class="auth-head">' . $logoHtml . '<h1>' . self::e($title) . '</h1><p>' . self::e($subtitle) . '</p></div>'
            . $errorHtml
            . '<form method="POST" action="' . self::e($action) . '" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . self::e($csrf) . '" />'
            . $nameField
            . '<div class="field"><label for="email">Email</label><input id="email" name="email" type="email" required autocomplete="email" placeholder="admin@example.com" /></div>'
            . '<div class="field"><label for="password">Password</label><input id="password" name="password" type="password" required minlength="8" autocomplete="' . ($isSetup ? 'new-password' : 'current-password') . '" placeholder="••••••••" /></div>'
            . '<button type="submit" class="btn btn-primary btn-full">' . self::e($btnLabel) . '</button>'
            . '</form>'
            . '</main></body></html>';
    }

    public static function renderLayout(
        string $title,
        string $activeNav,
        array $user,
        string $csrf,
        string $publishStatus,
        string $contentHtml,
        ?string $flashSuccess = null,
        ?string $flashError = null,
    ): string {
        $brand = Bootstrap::schema()['branding'] ?? [];
        $brandName = self::e($brand['name'] ?? 'Web Template CMS');
        $accent = self::e($brand['accent'] ?? '#10b981');
        $logoUrl = (string) ($brand['logoUrl'] ?? '');
        $hasCustomCss = is_file(Bootstrap::baseDir() . '/public/custom.css');
        $collections = Bootstrap::schema()['collections'] ?? [];

        $logoHtml = $logoUrl !== ''
            ? '<img src="' . self::e($logoUrl) . '" alt="' . $brandName . '" style="height:26px;" />'
            : '<span class="brand-dot"></span><span>' . $brandName . '</span>';

        $navItems = '<a class="nav-link' . ($activeNav === 'dashboard' ? ' active' : '') . '" href="/admin">Dashboard</a>';
        $navItems .= '<div class="nav-section">Collections</div>';
        foreach ($collections as $slug => $cfg) {
            $cls = $activeNav === "col:{$slug}" ? ' active' : '';
            $navItems .= '<a class="nav-link' . $cls . '" href="/admin/collections/' . self::e($slug) . '">' . self::e($cfg['label'] ?? ucfirst($slug)) . '</a>';
        }
        $navItems .= '<a class="nav-link' . ($activeNav === 'col:media' ? ' active' : '') . '" href="/admin/collections/media">Media</a>';
        $navItems .= '<a class="nav-link' . ($activeNav === 'col:users' ? ' active' : '') . '" href="/admin/collections/users">Users</a>';
        $navItems .= '<div class="nav-section">Globals</div>';
        $navItems .= '<a class="nav-link' . ($activeNav === 'global:deploy' ? ' active' : '') . '" href="/admin/globals/deploy">Deployment / Rebuild</a>';

        [$pillClass, $pillText] = match ($publishStatus) {
            'dirty' => ['pill-warn', 'Unpublished changes'],
            'queued' => ['pill-info', 'Publish queued'],
            'publishing' => ['pill-info', 'Publishing…'],
            default => ['pill-ok', 'Up to date'],
        };

        $flashHtml = '';
        if ($flashSuccess) {
            $flashHtml .= '<div class="alert alert-success">' . self::e($flashSuccess) . '</div>';
        }
        if ($flashError) {
            $flashHtml .= '<div class="alert alert-error">' . self::e($flashError) . '</div>';
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width,initial-scale=1" />'
            . '<title>' . self::e($title) . ' · ' . $brandName . '</title>'
            . self::baseCss($accent)
            . ($hasCustomCss ? '<link rel="stylesheet" href="/custom.css" />' : '')
            . '</head><body>'
            . '<div class="shell">'
            . '<aside class="sidebar">'
            . '<a class="brand" href="/admin">' . $logoHtml . '</a>'
            . '<nav class="nav">' . $navItems . '</nav>'
            . '<div class="sidebar-foot">'
            . '<div class="user-meta"><strong>' . self::e($user['name'] ?: $user['email']) . '</strong><span>' . self::e($user['email']) . '</span></div>'
            . '<form method="POST" action="/admin/logout"><input type="hidden" name="_csrf" value="' . self::e($csrf) . '" /><button class="btn btn-ghost btn-sm" type="submit">Log out</button></form>'
            . '</div></aside>'
            . '<div class="main-wrap">'
            . '<header class="topbar">'
            . '<div class="topbar-title"><h1>' . self::e($title) . '</h1></div>'
            . '<div class="topbar-actions">'
            . '<span class="pill ' . $pillClass . '">' . self::e($pillText) . '</span>'
            . '<form method="POST" action="/admin/globals/deploy" style="margin:0">'
            . '<input type="hidden" name="_csrf" value="' . self::e($csrf) . '" />'
            . '<input type="hidden" name="_redirect" value="' . self::e($_SERVER['REQUEST_URI'] ?? '/admin') . '" />'
            . '<button type="submit" class="btn btn-primary btn-sm">Publish Site</button>'
            . '</form>'
            . '</div></header>'
            . '<main class="content">' . $flashHtml . $contentHtml . '</main>'
            . '</div></div>'
            . self::adminScripts()
            . '</body></html>';
    }

    private static function baseCss(string $accent): string
    {
        return '<style>
:root {
  --accent: ' . $accent . ';
  --bg: #09090b;
  --surface: #121216;
  --surface-2: #18181f;
  --border: #27272f;
  --text: #f4f4f5;
  --muted: #a1a1aa;
  --danger: #f43f5e;
  --warn: #f59e0b;
  --info: #38bdf8;
}
* { box-sizing: border-box; }
body { margin: 0; font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.5; }
a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
.shell { display: grid; grid-template-columns: 248px 1fr; min-height: 100vh; }
.sidebar { background: var(--surface); border-right: 1px solid var(--border); padding: 20px 16px; display: flex; flex-direction: column; gap: 20px; }
.brand { display: flex; align-items: center; gap: 10px; font-weight: 800; font-size: 1rem; color: var(--text); text-decoration: none !important; padding: 4px 8px; }
.brand-dot { width: 10px; height: 10px; border-radius: 999px; background: var(--accent); box-shadow: 0 0 12px var(--accent); }
.brand-badge { width: 42px; height: 42px; border-radius: 12px; background: color-mix(in srgb, var(--accent) 18%, transparent); border: 1px solid color-mix(in srgb, var(--accent) 45%, transparent); color: var(--accent); display: grid; place-items: center; font-weight: 800; margin: 0 auto 14px; text-transform: uppercase; }
.nav { display: flex; flex-direction: column; gap: 4px; flex: 1; }
.nav-section { font-size: 0.7rem; text-transform: uppercase; letter-spacing: .1em; color: var(--muted); padding: 14px 10px 4px; font-weight: 700; }
.nav-link { display: block; padding: 9px 12px; border-radius: 10px; color: var(--muted); font-size: .9rem; font-weight: 500; text-decoration: none !important; }
.nav-link:hover { background: var(--surface-2); color: var(--text); }
.nav-link.active { background: color-mix(in srgb, var(--accent) 14%, transparent); color: var(--accent); font-weight: 600; }
.sidebar-foot { border-top: 1px solid var(--border); padding-top: 14px; display: flex; flex-direction: column; gap: 10px; }
.user-meta { display: flex; flex-direction: column; font-size: .8rem; overflow: hidden; }
.user-meta span { color: var(--muted); white-space: nowrap; text-overflow: ellipsis; overflow: hidden; }
.main-wrap { display: flex; flex-direction: column; min-width: 0; }
.topbar { position: sticky; top: 0; z-index: 20; background: color-mix(in srgb, var(--bg) 88%, transparent); backdrop-filter: blur(10px); border-bottom: 1px solid var(--border); padding: 14px 28px; display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
.topbar h1 { margin: 0; font-size: 1.15rem; font-weight: 700; }
.topbar-actions { display: flex; align-items: center; gap: 10px; }
.content { padding: 28px; max-width: 1120px; width: 100%; }
.card { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; padding: 22px; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; }
.stat-card { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; padding: 20px; display: flex; flex-direction: column; gap: 6px; text-decoration: none !important; color: var(--text); transition: border-color .15s; }
.stat-card:hover { border-color: var(--accent); }
.stat-num { font-size: 2rem; font-weight: 800; line-height: 1.1; }
.stat-label { color: var(--muted); font-size: .85rem; }
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: .88rem; }
th, td { text-align: left; padding: 12px 14px; border-bottom: 1px solid var(--border); }
th { color: var(--muted); font-size: .75rem; text-transform: uppercase; letter-spacing: .06em; }
tr:hover td { background: var(--surface-2); }
.stack { display: flex; flex-direction: column; gap: 16px; }
.row { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.field { display: flex; flex-direction: column; gap: 6px; }
.field label { font-size: .8rem; font-weight: 600; color: #d4d4d8; }
.field small { font-size: .75rem; color: var(--muted); }
input[type=text], input[type=email], input[type=password], input[type=search], select, textarea { width: 100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border); background: var(--bg); color: var(--text); font: inherit; font-size: .9rem; }
input:focus, select:focus, textarea:focus { outline: none; border-color: var(--accent); }
textarea { min-height: 100px; resize: vertical; }
textarea.md-editor { min-height: 260px; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .86rem; }
.group-box { border: 1px solid var(--border); border-radius: 14px; padding: 18px; background: var(--surface-2); display: flex; flex-direction: column; gap: 14px; }
.group-title { font-size: .82rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--muted); margin: 0; }
.btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 16px; border-radius: 10px; border: 1px solid transparent; font: inherit; font-size: .86rem; font-weight: 600; cursor: pointer; text-decoration: none !important; }
.btn-primary { background: var(--accent); color: #052e16; }
.btn-primary:hover { filter: brightness(1.08); }
.btn-ghost { background: transparent; border-color: var(--border); color: var(--text); }
.btn-ghost:hover { background: var(--surface-2); }
.btn-danger { background: color-mix(in srgb, var(--danger) 15%, transparent); border-color: color-mix(in srgb, var(--danger) 40%, transparent); color: #fda4af; }
.btn-sm { padding: 6px 12px; font-size: .8rem; }
.btn-full { width: 100%; }
.pill { display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 999px; font-size: .75rem; font-weight: 600; }
.pill-ok { background: color-mix(in srgb, var(--accent) 16%, transparent); color: var(--accent); }
.pill-warn { background: color-mix(in srgb, var(--warn) 16%, transparent); color: #fbbf24; }
.pill-info { background: color-mix(in srgb, var(--info) 16%, transparent); color: #7dd3fc; }
.pill-muted { background: var(--surface-2); color: var(--muted); border: 1px solid var(--border); }
.alert { padding: 12px 16px; border-radius: 12px; font-size: .88rem; margin-bottom: 18px; }
.alert-success { background: color-mix(in srgb, var(--accent) 14%, transparent); border: 1px solid color-mix(in srgb, var(--accent) 35%, transparent); color: #6ee7b7; }
.alert-error { background: color-mix(in srgb, var(--danger) 14%, transparent); border: 1px solid color-mix(in srgb, var(--danger) 35%, transparent); color: #fda4af; }
.auth-body { display: grid; place-items: center; min-height: 100vh; padding: 20px; }
.auth-card { width: 100%; max-width: 400px; background: var(--surface); border: 1px solid var(--border); border-radius: 20px; padding: 30px; }
.auth-head { text-align: center; margin-bottom: 22px; }
.auth-head h1 { margin: 0; font-size: 1.35rem; }
.auth-head p { margin: 6px 0 0; font-size: .88rem; color: var(--muted); }
.media-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 14px; }
.media-card { background: var(--surface-2); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; display: flex; flex-direction: column; }
.media-thumb { height: 130px; background: var(--bg); display: grid; place-items: center; overflow: hidden; }
.media-thumb img { width: 100%; height: 100%; object-fit: cover; }
.media-body { padding: 10px 12px; display: flex; flex-direction: column; gap: 6px; font-size: .78rem; }
.toolbar { display: flex; gap: 6px; flex-wrap: wrap; }
.toolbar button { padding: 4px 8px; border-radius: 6px; border: 1px solid var(--border); background: var(--surface-2); color: var(--text); font-size: .76rem; cursor: pointer; }
.toolbar button:hover { border-color: var(--accent); }
.token-box { font-family: ui-monospace, monospace; background: var(--bg); border: 1px dashed var(--accent); padding: 12px; border-radius: 10px; word-break: break-all; font-size: .82rem; color: var(--accent); }
@media (max-width: 860px) { .shell { grid-template-columns: 1fr; } .sidebar { border-right: none; border-bottom: 1px solid var(--border); } .content { padding: 18px; } }
</style>';
    }

    private static function adminScripts(): string
    {
        return '<script>
document.addEventListener("click", function(e) {
  const btn = e.target.closest("[data-md-insert]");
  if (btn) {
    const target = document.getElementById(btn.dataset.target);
    if (!target) return;
    const snippet = btn.dataset.mdInsert;
    const start = target.selectionStart || 0;
    const end = target.selectionEnd || 0;
    const val = target.value;
    target.value = val.slice(0, start) + snippet + val.slice(end);
    target.focus();
    target.selectionStart = target.selectionEnd = start + snippet.length;
  }
  const copyBtn = e.target.closest("[data-copy]");
  if (copyBtn && navigator.clipboard) {
    navigator.clipboard.writeText(copyBtn.dataset.copy).then(function() {
      const orig = copyBtn.textContent;
      copyBtn.textContent = "Copied!";
      setTimeout(function() { copyBtn.textContent = orig; }, 1200);
    });
  }
});
</script>';
    }
}
