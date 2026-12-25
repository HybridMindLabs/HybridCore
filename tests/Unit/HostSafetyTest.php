<?php

namespace Tests\Unit;

use App\Support\HostSafety;
use PHPUnit\Framework\TestCase;

class HostSafetyTest extends TestCase
{
    public function test_rejects_loopback(): void
    {
        $this->assertFalse(HostSafety::isSafePublicHost('127.0.0.1'));
    }

    public function test_rejects_private_ranges(): void
    {
        $this->assertFalse(HostSafety::isSafePublicHost('10.0.0.5'));
        $this->assertFalse(HostSafety::isSafePublicHost('192.168.1.1'));
        $this->assertFalse(HostSafety::isSafePublicHost('172.16.0.1'));
    }

    public function test_rejects_link_local_and_cloud_metadata(): void
    {
        $this->assertFalse(HostSafety::isSafePublicHost('169.254.169.254'));
    }

    public function test_accepts_public_ip(): void
    {
        $this->assertTrue(HostSafety::isSafePublicHost('8.8.8.8'));
    }

    public function test_rejects_unresolvable_hostname(): void
    {
        $this->assertFalse(HostSafety::isSafePublicHost('this-host-does-not-resolve.invalid'));
    }

    public function test_rejects_ipv4_mapped_ipv6_private_and_loopback(): void
    {
        $this->assertFalse(HostSafety::isSafePublicIp('::ffff:127.0.0.1'));
        $this->assertFalse(HostSafety::isSafePublicIp('::ffff:169.254.169.254'));
        $this->assertFalse(HostSafety::isSafePublicIp('::ffff:10.0.0.1'));
        $this->assertTrue(HostSafety::isSafePublicIp('::ffff:8.8.8.8'));
    }

    public function test_rejects_rfc6598_cgnat_and_ipv6_internal_ranges(): void
    {
        $this->assertFalse(HostSafety::isSafePublicIp('100.64.0.1'));
        $this->assertFalse(HostSafety::isSafePublicIp('100.127.255.254'));
        $this->assertFalse(HostSafety::isSafePublicIp('::1'));
        $this->assertFalse(HostSafety::isSafePublicIp('fd00::1'));
        $this->assertFalse(HostSafety::isSafePublicIp('fe80::1'));
    }

    public function test_rejects_local_hostnames(): void
    {
        $this->assertFalse(HostSafety::isSafePublicHost('localhost'));
        $this->assertFalse(HostSafety::isSafePublicHost('sub.localhost'));
        $this->assertFalse(HostSafety::isSafePublicHost('printer.local'));
        $this->assertFalse(HostSafety::isSafePublicHost('metadata.google.internal'));
    }

    public function test_is_safe_public_url_enforces_scheme_and_ip_rules(): void
    {
        $this->assertFalse(HostSafety::isSafePublicUrl('file:///etc/passwd'));
        $this->assertFalse(HostSafety::isSafePublicUrl('gopher://8.8.8.8:70/1'));
        $this->assertFalse(HostSafety::isSafePublicUrl('http://127.0.0.1/hook'));
        $this->assertFalse(HostSafety::isSafePublicUrl('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(HostSafety::isSafePublicUrl('https://[::ffff:127.0.0.1]/hook'));
        $this->assertFalse(HostSafety::isSafePublicUrl('http://8.8.8.8/hook', requireHttps: true));
        $this->assertTrue(HostSafety::isSafePublicUrl('https://8.8.8.8/hook', requireHttps: true));
    }
}
