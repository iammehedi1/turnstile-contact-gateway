<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Security\FormStamp;
use ContactGateway\Security\Signature;
use ContactGateway\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** The WordPress plugin re-implements signing without Composer; prove it matches the gateway byte for byte. */
final class WordPressSignerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/wordpress-plugin/contact-gateway/includes/class-cg-signer.php';
    }

    public function testPluginSignatureVerifiesInTheGateway(): void
    {
        $body = '{"name":"Ada Example","client_ip":"198.51.100.4"}';
        $headers = \CG_Signer::headers(TestApp::INBOUND_SECRET, 'wp_0123', 1_800_000_000, $body);

        self::assertSame(Signature::headers(TestApp::INBOUND_SECRET, 'wp_0123', 1_800_000_000, $body), $headers);
        self::assertTrue(Signature::verify(TestApp::INBOUND_SECRET, $headers['webhook-id'], $headers['webhook-timestamp'], $headers['webhook-signature'], $body, 1_800_000_000, 300));
    }

    public function testPluginStampIsAcceptedByTheGateway(): void
    {
        self::assertSame(FormStamp::issue(TestApp::INBOUND_SECRET, 1_800_000_000), \CG_Signer::stamp(TestApp::INBOUND_SECRET, 1_800_000_000));
        self::assertSame([FormStamp::OK, 0], FormStamp::check(\CG_Signer::stamp(TestApp::INBOUND_SECRET, 1_800_000_000), TestApp::INBOUND_SECRET, 1_800_000_010, 3, 7200));
    }

    public function testRequestIdsAreUnique(): void
    {
        self::assertMatchesRegularExpression('/^wp_[0-9a-f]{24}$/', \CG_Signer::request_id());
        self::assertNotSame(\CG_Signer::request_id(), \CG_Signer::request_id());
    }
}
