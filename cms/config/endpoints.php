<?php

declare(strict_types=1);

/**
 * Custom REST API Endpoints Extension Hook
 *
 * Child templates and sites can register additional /api/* endpoints here without
 * modifying cms/src/, keeping upstream merges from web-template-php conflict-free.
 *
 * Format:
 *   return [
 *       [
 *           'method' => 'POST',
 *           'path' => '/api/forms/contact',
 *           'handler' => static function (array $ctx): never {
 *               // $ctx provides: db, auth, repo, storage, publisher, body, user
 *               \MicroCms\Bootstrap::json(['success' => true]);
 *           },
 *       ],
 *   ];
 */
return [];
