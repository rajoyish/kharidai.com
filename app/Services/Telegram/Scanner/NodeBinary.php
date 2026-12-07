<?php

namespace App\Services\Telegram\Scanner;

use Symfony\Component\Process\ExecutableFinder;

/**
 * Finds the Node binary the scanner runs on, the same way
 * scripts/ssr-server.sh does: an explicit TELEGRAM_SCANNER_NODE_BIN, then
 * PATH, then where cPanel keeps its Node builds. cPanel cron runs with a
 * minimal PATH, so a bare `node` cannot be assumed.
 */
class NodeBinary
{
    public function resolve(): ?string
    {
        $configured = config('telegram.scanner.node_bin');

        if (filled($configured)) {
            return is_executable((string) $configured) ? (string) $configured : null;
        }

        $onPath = (new ExecutableFinder)->find('node');

        if ($onPath !== null) {
            return $onPath;
        }

        $home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?: '');
        $candidates = [
            ...(glob('/opt/cpanel/ea-nodejs*/bin/node') ?: []),
            ...($home !== '' ? (glob($home.'/nodevenv/*/*/bin/node') ?: []) : []),
        ];

        rsort($candidates, SORT_NATURAL);

        foreach ($candidates as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
