<?php

declare(strict_types=1);

/**
 * Shared bootstrap for CLI tools: loads config and returns the service container.
 * CLI tools must run as the "vpngw" user (owner of the DB and lock directory).
 */

use VpnGw\Config;
use VpnGw\Container;
use VpnGw\Http\Session;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

// the same time zone as the web part (deploy/php-fpm/vpngw.conf): php-cli on Debian has none
// set and would use UTC — the digest hour and report days must be local time
if ((string) ini_get('date.timezone') === '') {
    date_default_timezone_set('Europe/Kyiv');
}

$cliSession = [];
return new Container(Config::load(dirname(__DIR__)), new Session($cliSession));
