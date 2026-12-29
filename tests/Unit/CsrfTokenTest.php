<?php
declare(strict_types=1);

use GlpiPlugin\Mailblast\Service\CsrfToken;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Service/CsrfToken.php';

final class CsrfTokenTest extends TestCase
{
    public function testGlpi11UsesTheLegacyTokenProvider(): void
    {
        $calls = 0;
        $standaloneValue = null;

        $token = CsrfToken::forVersion(
            '11.0.15',
            static function (bool $standalone) use (&$calls, &$standaloneValue): string {
                ++$calls;
                $standaloneValue = $standalone;
                return 'glpi11-csrf-token';
            }
        );

        self::assertSame('glpi11-csrf-token', $token);
        self::assertSame(1, $calls);
        self::assertFalse($standaloneValue);
    }

    public function testGlpi11CanRequestAStandaloneToken(): void
    {
        $token = CsrfToken::forVersion(
            '11.0.15',
            static fn(bool $standalone): string => $standalone ? 'standalone-token' : 'session-token',
            true
        );

        self::assertSame('standalone-token', $token);
    }

    public function testGlpi12And13NeverCallTheLegacyTokenProvider(): void
    {
        foreach ([
            '12.0.0-dev',
            '12.0.0-RC1',
            '12.0.0',
            '12.0.4',
            '13.0.0-dev',
            '13.0.0',
            'invalid-version',
        ] as $version) {
            $called = false;

            $token = CsrfToken::forVersion(
                $version,
                static function (bool $standalone) use (&$called): string {
                    $called = true;
                    return 'legacy-token-must-not-be-requested';
                }
            );

            self::assertSame('', $token, 'GLPI ' . $version . ' must not receive a legacy token.');
            self::assertFalse($called, 'GLPI ' . $version . ' must not invoke Session::getNewCSRFToken().');
        }
    }
}
