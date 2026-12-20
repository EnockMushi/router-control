<?php
declare(strict_types=1);

require_once __DIR__ . '/../util.php';
require_once __DIR__ . '/../network.php';

/**
 * Local network / ARP adapter.
 *
 * Discovers the real default gateway (router IP) and real devices currently
 * present in this Windows PC's ARP cache. This adapter is discovery-only:
 * it does not enforce blocks because ARP/mDNS data alone cannot tell us how
 * to ask the router to block a client. Use a router API adapter for control.
 */
class LocalNetworkAdapter {
    public function listDevices(): array {
        return rc_scan_arp_devices();
    }

    public function setBlocked(array $device, bool $blocked): array {
        throw new RuntimeException(
            'Local network mode discovers real devices but cannot enforce blocking. '
            . 'Switch to a router API mode (e.g. MikroTik) or add an adapter for your router model.'
        );
    }
}
