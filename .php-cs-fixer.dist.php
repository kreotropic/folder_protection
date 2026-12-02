<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Ricardo Ferreira <rsfneg@gmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Nextcloud's own coding standard. The fixer lives in vendor-bin/cs-fixer, not in
// vendor/: tests/bootstrap.php loads vendor/autoload.php before the server's
// autoloader, and the fixer's Symfony packages would shadow the server's copies there.
require_once __DIR__ . '/vendor-bin/cs-fixer/vendor/autoload.php';

use Nextcloud\CodingStandard\Config;

$config = new Config();
$config
	->getFinder()
	->in([
		__DIR__ . '/appinfo',
		__DIR__ . '/lib',
		__DIR__ . '/tests',
	]);

return $config;
