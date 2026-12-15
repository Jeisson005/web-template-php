#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * 1-minute cron worker for latest-wins queued static rebuilds.
 *
 * Example cPanel cron:
 *   * * * * * cd /path/to/cms && [ -f data/site-publish.pending ] && /usr/local/bin/php bin/publish-pending.php >/dev/null 2>&1
 */
require_once dirname(__DIR__) . '/src/Bootstrap.php';

use MicroCms\Bootstrap;
use MicroCms\Database;
use MicroCms\SitePublisher;

Bootstrap::init(dirname(__DIR__));

$db = new Database();
$publisher = new SitePublisher($db);
$result = $publisher->processPending();

fwrite(STDOUT, "[publish-pending] result={$result}\n");
exit($result === SitePublisher::FAILED ? 1 : 0);
