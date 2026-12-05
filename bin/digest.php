<?php

declare(strict_types=1);

/**
 * Sends the administrators' digest when it is due («Пошта» → «Дайджест»). Run hourly by the
 * vpn-gw-cleanup timer; does nothing when the digest is off or the period was already sent.
 *   sudo -u vpngw php bin/digest.php          # scheduled run
 *   sudo -u vpngw php bin/digest.php --now    # send for the latest period now (test)
 */

/** @var VpnGw\Container $c */
$c = require __DIR__ . '/bootstrap.php';
$digest = $c->digest();
$r = in_array('--now', $argv, true) ? $digest->run($digest->manualPeriod(), 'cli') : $digest->run();
if ($r['status'] !== 'not_due') {
    fwrite(STDOUT, sprintf("digest %s: %s – %s, recipients %d, delivered %d\n", $r['status'],
        $r['period']['from'] ?? '', $r['period']['to'] ?? '', $r['recipients'], $r['sent']));
}
exit($r['status'] === 'failed' ? 1 : 0);
