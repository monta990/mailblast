<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];
$read = static function (string $path) use ($root, &$errors): string {
    $fullPath = $root . '/' . $path;
    if (!is_file($fullPath) || !is_readable($fullPath)) {
        $errors[] = "Required file is missing or unreadable: {$path}";
        return '';
    }
    $content = file_get_contents($fullPath);
    if ($content === false) {
        $errors[] = "Could not read: {$path}";
        return '';
    }
    return $content;
};

$setup = $read('setup.php');
$pluginXml = $read('plugin.xml');
$hook = $read('hook.php');
$controller = $read('src/Controller/MailBlastController.php');
$queue = $read('src/Service/QueueService.php');
$action = $read('src/Service/ActionService.php');
$viewService = $read('src/Service/ViewService.php');
$csrfToken = $read('src/Service/CsrfToken.php');
$sendJavascript = $read('public/js/mailblast_send.js');
$configTemplate = $read('templates/config.html.twig');

$version = null;
if (preg_match("/define\\('PLUGIN_MAILBLAST_VERSION',\\s*'([^']+)'\\)/", $setup, $match) === 1) {
    $version = $match[1];
} else {
    $errors[] = 'PLUGIN_MAILBLAST_VERSION is missing from setup.php.';
}

if ($version !== null) {
    if (!str_contains($setup, "'csp_compliant' => true")) {
        $errors[] = 'The plugin must declare strict boolean CSP compatibility.';
    }

    $javascriptUrlPattern = '~\bhref\s*=\s*(?:"|\')?\s*javascript\s*:~i';
    $javascriptUrlCases = [
        '<a href="javascript:alert(1)">x</a>' => true,
        "<a href='JaVaScRiPt:alert(1)'>x</a>" => true,
        '<a href=javascript:alert(1)>x</a>' => true,
        '<a href="https://example.com/">x</a>' => false,
    ];
    foreach ($javascriptUrlCases as $markup => $expectedUnsafe) {
        if ((preg_match($javascriptUrlPattern, $markup) === 1) !== $expectedUnsafe) {
            $errors[] = 'JavaScript URL validation regression: unsafe links must be rejected and HTTPS links accepted.';
            break;
        }
    }

    $templateFiles = glob($root . '/templates/*.html.twig') ?: [];
    foreach ($templateFiles as $templateFile) {
        $template = file_get_contents($templateFile);
        if ($template === false) {
            $errors[] = 'Could not read template: ' . basename($templateFile);
            continue;
        }
        $templateName = basename($templateFile);

        if (preg_match('/\\s+on[a-z]+\\s*=/i', $template) === 1) {
            $errors[] = "Inline event handler attribute found in {$templateName}.";
        }
        if (preg_match($javascriptUrlPattern, $template) === 1) {
            $errors[] = "JavaScript URL found in {$templateName}.";
        }

        if (preg_match_all('/<script\\b([^>]*)>/i', $template, $scriptMatches) > 0) {
            foreach ($scriptMatches[1] as $attributes) {
                if (preg_match('/(?:^|\\s)nonce\\s*=/i', $attributes) !== 1) {
                    $errors[] = "Script tag without a GLPI CSP nonce found in {$templateName}.";
                    break;
                }
            }
        }
    }

    $sendTemplate = $read('templates/send.html.twig');
    if (!str_contains($sendTemplate, '{{ script_tags|raw }}')) {
        $errors[] = 'The send template must render script tags produced by GLPI Html::script().';
    }
    if (str_contains($sendTemplate, 'csp_nonce()')) {
        $errors[] = 'The send template must not depend on Twig csp_nonce(), which is absent in older supported GLPI 11 releases.';
    }
    if (preg_match(
        '/^[ \t]*\$editorConfigUrl[ \t]*=[ \t]*\'plugins\/mailblast\/EditorConfig\/\'[ \t]*\.[ \t]*\$bodyId[ \t]*;[ \t]*$/m',
        $controller
    ) !== 1) {
        $errors[] = 'The editor configuration script URL must be relative to the GLPI root.';
    }
    if (substr_count($viewService, '\\Html::script(') < 3) {
        $errors[] = 'The send page must load the editor configuration and both plugin scripts through GLPI Html::script().';
    }
    foreach ([
        'plugins/mailblast/js/mailblast_editor.js',
        'plugins/mailblast/js/mailblast_send.js',
    ] as $runtimeAsset) {
        if (!str_contains($viewService, $runtimeAsset)) {
            $errors[] = "The ViewService is missing the GLPI public asset URL: {$runtimeAsset}.";
        }
    }
    if (str_contains($viewService, 'plugins/mailblast/public/js/')) {
        $errors[] = 'Browser-facing plugin asset URLs must not include the physical public/ directory.';
    }
    if (!str_contains($setup, "define('PLUGIN_MAILBLAST_MIN_GLPI', '11.0.0')")) {
        $errors[] = 'The declared minimum GLPI version changed unexpectedly.';
    }
    if (!str_contains($setup, "define('PLUGIN_MAILBLAST_MAX_GLPI', '13.99.99')")) {
        $errors[] = 'The declared maximum GLPI version changed unexpectedly.';
    }
    if (!class_exists(SimpleXMLElement::class)) {
        $errors[] = 'SimpleXML is required to validate plugin.xml.';
    } else {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($pluginXml, SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false) {
            $errors[] = 'plugin.xml is not valid XML.';
        } else {
            if ((string) $xml->key !== 'mailblast') {
                $errors[] = 'plugin.xml key must remain mailblast.';
            }
            $compatibility = [];
            $downloadUrl = '';
            $previousCompatibility = [];
            $previousDownloadUrl = '';
            foreach ($xml->versions->version as $release) {
                $releaseVersion = (string) $release->num;
                if ($releaseVersion === $version || $releaseVersion === '1.8.5') {
                    $releaseCompatibility = [];
                    foreach ($release->compatibility as $item) {
                        $releaseCompatibility[] = (string) $item;
                    }
                    if ($releaseVersion === $version) {
                        $compatibility = $releaseCompatibility;
                        $downloadUrl = (string) $release->download_url;
                    } else {
                        $previousCompatibility = $releaseCompatibility;
                        $previousDownloadUrl = (string) $release->download_url;
                    }
                }
            }
            sort($compatibility);
            $expected = ['~11.0', '~12.0', '~13.0'];
            sort($expected);
            if ($compatibility !== $expected) {
                $errors[] = 'plugin.xml 1.8.6 compatibility must include GLPI 11, 12 and 13.';
            }

            $expectedDownloadUrl = sprintf(
                'https://github.com/monta990/mailblast/releases/download/%1$s/mailblast-%1$s.zip',
                $version
            );
            if ($downloadUrl !== $expectedDownloadUrl) {
                $errors[] = 'plugin.xml download URL must point to the installable ZIP for the current plugin version.';
            }

            sort($previousCompatibility);
            if ($previousCompatibility !== ['~11.0', '~12.0']) {
                $errors[] = 'The historical 1.8.5 catalog entry must remain limited to GLPI 11 and 12.';
            }
            if ($previousDownloadUrl !== 'https://github.com/monta990/mailblast/releases/download/1.8.5/mailblast-1.8.5.zip') {
                $errors[] = 'The historical 1.8.5 catalog entry must retain its original ZIP URL.';
            }
            if ($version !== '1.8.6') {
                $errors[] = 'This compatibility release must use plugin version 1.8.6.';
            }
        }
    }
}

$requiredRuntimeFiles = [
    'src/Service/CsrfToken.php',
    'setup.php', 'hook.php', 'plugin.xml', 'src/MailBlastMenu.php',
    'src/Controller/MailBlastController.php',
    'src/Service/ActionService.php', 'src/Service/AttachmentService.php',
    'src/Service/ConfigurationService.php', 'src/Service/ContentService.php',
    'src/Service/MailService.php', 'src/Service/QueueService.php',
    'src/Service/RecipientService.php', 'src/Service/ReportService.php',
    'src/Service/ViewService.php', 'templates/config.html.twig',
    'templates/send.html.twig',
    'public/js/mailblast_editor.js', 'public/js/mailblast_send.js',
];
foreach ($requiredRuntimeFiles as $path) {
    $read($path);
}

if (is_dir($root . '/js')) {
    $errors[] = 'Obsolete JavaScript directory found at js/; use public/js/ only.';
}

$srcRoot = $root . '/src';
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($srcRoot, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $source = file_get_contents($file->getPathname());
    if ($source === false) {
        $errors[] = 'Could not read source file: ' . $file->getPathname();
        continue;
    }
    if (preg_match('/^namespace\\s+([^;]+);/m', $source, $namespaceMatch) !== 1) {
        $errors[] = 'PSR-4 namespace declaration is missing: ' . $file->getPathname();
        continue;
    }
    if (preg_match('/^(?:final\\s+|abstract\\s+)?(?:class|interface|trait|enum)\\s+([A-Za-z_][A-Za-z0-9_]*)/m', $source, $classMatch) !== 1) {
        $errors[] = 'No class-like declaration was found: ' . $file->getPathname();
        continue;
    }

    $relative = substr($file->getPathname(), strlen($srcRoot) + 1);
    $expectedClass = 'GlpiPlugin\\Mailblast\\'
        . str_replace('/', '\\', substr($relative, 0, -4));
    $actualClass = trim($namespaceMatch[1]) . '\\' . $classMatch[1];
    if ($actualClass !== $expectedClass) {
        $errors[] = "PSR-4 mismatch in {$relative}: expected {$expectedClass}, found {$actualClass}.";
    }
}

if (
    !str_contains($csrfToken, 'Session::getNewCSRFToken')
    || str_contains($controller, 'Session::getNewCSRFToken')
    || str_contains($viewService, 'Session::getNewCSRFToken')
) {
    $errors[] = 'Legacy CSRF token calls must be isolated in the GLPI 11-only CsrfToken provider.';
}

require_once $root . '/src/Service/CsrfToken.php';
$legacyProviderCalls = 0;
$glpi11Token = \GlpiPlugin\Mailblast\Service\CsrfToken::forVersion(
    '11.0.15',
    static function (bool $standalone) use (&$legacyProviderCalls): string {
        ++$legacyProviderCalls;
        return 'glpi11-token';
    }
);
if ($glpi11Token !== 'glpi11-token' || $legacyProviderCalls !== 1) {
    $errors[] = 'GLPI 11 must use the legacy CSRF provider exactly once.';
}

foreach (['12.0.0-dev', '12.0.0-RC1', '12.0.0', '12.0.4', '13.0.0-dev', '13.0.0'] as $glpiVersion) {
    $providerCalled = false;
    $token = \GlpiPlugin\Mailblast\Service\CsrfToken::forVersion(
        $glpiVersion,
        static function (bool $standalone) use (&$providerCalled): string {
            $providerCalled = true;
            return 'unexpected-legacy-token';
        }
    );
    if ($token !== '' || $providerCalled) {
        $errors[] = "GLPI {$glpiVersion} must not invoke the legacy CSRF token provider.";
    }
}
foreach ([$read('templates/send.html.twig'), $configTemplate] as $csrfTemplate) {
    if (
        !str_contains($csrfTemplate, '{% if csrf_token is not empty %}')
        || !str_contains($csrfTemplate, 'name="_glpi_csrf_token"')
    ) {
        $errors[] = 'Legacy CSRF form fields must only render when the GLPI 11 token exists.';
        break;
    }
}
if (
    !str_contains($sendJavascript, 'function mbAppendCsrfToken(')
    || !str_contains($sendJavascript, "if (value) formData.append('_glpi_csrf_token', value);")
    || substr_count($sendJavascript, 'mbAppendCsrfToken(fd') < 4
) {
    $errors[] = 'AJAX requests must add a legacy CSRF field only when the GLPI 11 token exists.';
}
if (str_contains($controller, 'Session::getNewCSRFToken')) {
    $errors[] = 'Controller must use the centralized CsrfToken provider, not the legacy API directly.';
}

if (!str_contains($controller, 'extends AbstractController')) {
    $errors[] = 'The modern Symfony controller base class is missing.';
}
if (!str_contains($controller, '#[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]')) {
    $errors[] = 'Authenticated route security metadata is missing.';
}
if (substr_count($controller, "Session::checkRight('config', UPDATE)") < 4) {
    $errors[] = 'Every controller endpoint must retain the GLPI config/UPDATE permission check.';
}
if (!str_contains($controller, "'queue_process' =>") || !str_contains($controller, "'queue_init' =>")) {
    $errors[] = 'The existing browser-driven queue actions were changed or removed.';
}
if (!str_contains($queue, "ConfigurationService::CONFIG_CONTEXT") || !str_contains($queue, "'payload_hash'")) {
    $errors[] = 'The queue metadata storage/integrity contract is missing.';
}
if (!str_contains($hook, "context' => 'plugin:mailblast'")) {
    $errors[] = 'The existing plugin configuration cleanup context changed.';
}
foreach (['composer.json', 'composer.lock'] as $path) {
    if (file_exists($root . '/' . $path)) {
        $errors[] = "Unexpected Composer file added to the production plugin root: {$path}";
    }
}
foreach (['vendor', 'front', 'ajax', 'inc'] as $path) {
    if (file_exists($root . '/' . $path)) {
        $errors[] = "Unexpected runtime directory found: {$path}";
    }
}
foreach (glob($root . '/locales/*.po') ?: [] as $poFile) {
    if (filesize($poFile) === 0) {
        $errors[] = 'Empty translation catalog: ' . basename($poFile);
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, array_map(static fn(string $error): string => 'ERROR: ' . $error, $errors)) . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "Mail Blast {$version}: release metadata, PSR-4 layout, protected endpoints and production architecture contracts are valid." . PHP_EOL);
