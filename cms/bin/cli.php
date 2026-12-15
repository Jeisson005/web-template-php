#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Lightweight CLI helper for Micro-CMS PHP.
 *
 * Usage:
 *   php bin/cli.php status
 *   php bin/cli.php seed-user admin@example.com secret1234 "Admin"
 *   php bin/cli.php publish "Release notes"
 */
require_once dirname(__DIR__) . '/src/Bootstrap.php';

use MicroCms\Auth;
use MicroCms\Bootstrap;
use MicroCms\Database;
use MicroCms\SitePublisher;
use MicroCms\Storage;

Bootstrap::init(dirname(__DIR__));

$command = $argv[1] ?? 'help';
$db = new Database();
$auth = new Auth($db);
$publisher = new SitePublisher($db);
$storage = new Storage($db, $publisher);

switch ($command) {
    case 'status':
        echo json_encode([
            'php' => PHP_VERSION,
            'db' => $db->driver(),
            'storage' => $storage->activeDriver(),
            'users' => count($auth->listUsers()),
            'publishState' => $publisher->status(),
            'webhookConfigured' => $publisher->enabled(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);

    case 'seed-user':
        $email = $argv[2] ?? '';
        $password = $argv[3] ?? '';
        $name = $argv[4] ?? 'Administrator';
        if ($email === '' || $password === '') {
            fwrite(STDERR, "Usage: php bin/cli.php seed-user <email> <password> [name]\n");
            exit(1);
        }
        $user = $auth->createUser($email, $password, $name, 'admin');
        $token = $auth->regenerateApiToken((int) $user['id']);
        echo json_encode(['user' => $user, 'apiToken' => $token], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);

    case 'publish':
        $notes = $argv[2] ?? 'CLI publish';
        $res = $publisher->request('cli', $notes);
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit($res['result'] === SitePublisher::FAILED ? 1 : 0);

    default:
        echo "Micro-CMS PHP CLI\n\nCommands:\n  status                                   Show DB, storage, users, and publish state\n  seed-user <email> <password> [name]      Create an admin user and generate an API token\n  publish [notes]                          Trigger global rebuild webhook (latest-wins)\n";
        exit(0);
}
