<?php

declare(strict_types=1);

namespace GlpiPlugin\Mailblast\Service;

/**
 * Provides GLPI 11's legacy CSRF token only while that core version is supported.
 *
 * GLPI 12+ applies CSRF protection in its HTTP framework and must not call
 * Session::getNewCSRFToken(), which is removed starting with GLPI 12.
 */
final class CsrfToken
{
    /**
     * Resolve the legacy token using an injectable provider for regression tests.
     *
     * @param string $glpiVersion Installed GLPI version.
     * @param callable(bool): string $legacyTokenProvider Legacy token provider.
     */
    public static function forVersion(
        string $glpiVersion,
        callable $legacyTokenProvider,
        bool $standalone = false,
    ): string {
        if (preg_match('/^11(?:\\.|$)/', $glpiVersion) !== 1) {
            return '';
        }

        return (string) $legacyTokenProvider($standalone);
    }

    /**
     * Get the form token required by GLPI 11.
     *
     * GLPI 12 and 13 never invoke the legacy Session API.
     */
    public static function get(bool $standalone = false): string
    {
        if (!defined('GLPI_VERSION')) {
            return '';
        }

        return self::forVersion(
            GLPI_VERSION,
            static function (bool $standalone): string {
                $legacyTokenProvider = [\Session::class, 'getNewCSRFToken'];
                $token = call_user_func($legacyTokenProvider, $standalone);
                return is_string($token) ? $token : (string) $token;
            },
            $standalone,
        );
    }
}
