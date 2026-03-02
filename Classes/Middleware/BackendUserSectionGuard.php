<?php

declare(strict_types=1);

namespace B13\BackendUserSectionLogin\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;
use TYPO3\CMS\Core\Utility\RootlineUtility;

/**
 * Intercepts requests to pages under a Backend User Section (doktype 6)
 * when no backend user is logged in. Instead of letting TYPO3 return a
 * generic 403, this middleware shows a helpful login prompt that directs
 * the user to the TYPO3 backend. Once logged in, the page auto-reloads.
 */
final class BackendUserSectionGuard implements MiddlewareInterface
{
    public function __construct(
        private readonly Context $context,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Backend user already authenticated — let TYPO3 handle normally
        // (PageInformationFactory will grant access based on PAGE_SHOW permission)
        if ($this->context->getPropertyFromAspect('backend.user', 'isLoggedIn', false)) {
            return $handler->handle($request);
        }

        $pageArguments = $request->getAttribute('routing');
        if (!$pageArguments instanceof PageArguments) {
            return $handler->handle($request);
        }

        $pageId = $pageArguments->getPageId();
        if ($pageId <= 0) {
            return $handler->handle($request);
        }

        $mountPoint = (string)($pageArguments->getArguments()['MP'] ?? '');
        if (!$this->isUnderBackendUserSection($pageId, $mountPoint)) {
            return $handler->handle($request);
        }

        // Page is under a Backend User Section and no backend user is logged in.
        // Show a login prompt instead of letting TYPO3 return a 403.
        return $this->createLoginRequiredResponse($request);
    }

    /**
     * Check if the requested page or any of its ancestors has doktype 6
     * (Backend User Section). Uses RootlineUtility which respects mount points
     * and workspace overlays.
     */
    private function isUnderBackendUserSection(int $pageId, string $mountPoint): bool
    {
        try {
            $rootline = GeneralUtility::makeInstance(RootlineUtility::class, $pageId, $mountPoint)->get();
        } catch (\Exception) {
            // Broken rootline — pass through and let TYPO3 handle the error
            return false;
        }

        foreach ($rootline as $page) {
            if ((int)($page['doktype'] ?? 0) === PageRepository::DOKTYPE_BE_USER_SECTION) {
                return true;
            }
        }

        return false;
    }

    private function createLoginRequiredResponse(ServerRequestInterface $request): ResponseInterface
    {
        $normalizedParams = $request->getAttribute('normalizedParams');
        $backendUrl = rtrim($normalizedParams?->getSiteUrl() ?? '/', '/') . '/typo3/';
        $config = $this->getBackendLoginConfiguration();
        $labels = $this->getTranslatedLabels($request);

        return new HtmlResponse(
            $this->renderLoginPage($backendUrl, $config, $labels),
            403,
            ['Cache-Control' => 'no-cache, no-store, must-revalidate']
        );
    }

    /**
     * @return array{pageTitle: string, heading: string, description: string, buttonLabel: string, hint: string, langCode: string}
     */
    private function getTranslatedLabels(ServerRequestInterface $request): array
    {
        $siteLanguage = $request->getAttribute('language');
        $languageService = $siteLanguage !== null
            ? $this->languageServiceFactory->createFromSiteLanguage($siteLanguage)
            : $this->languageServiceFactory->create('default');

        $prefix = 'LLL:EXT:backend_user_section_login/Resources/Private/Language/locallang.xlf:';

        return [
            'pageTitle' => $languageService->sL($prefix . 'pageTitle'),
            'heading' => $languageService->sL($prefix . 'heading'),
            'description' => $languageService->sL($prefix . 'description'),
            'buttonLabel' => $languageService->sL($prefix . 'buttonLabel'),
            'hint' => $languageService->sL($prefix . 'hint'),
            'langCode' => $siteLanguage?->getLocale()->getLanguageCode() ?? 'en',
        ];
    }

    /**
     * @return array{logoHtml: string, highlightColor: string, backgroundUrl: string, footnote: string, backendCssUrl: string, webfontsCssUrl: string, customCssUrls: list<string>}
     */
    private function getBackendLoginConfiguration(): array
    {
        try {
            $backendConfig = $this->extensionConfiguration->get('backend');
        } catch (\Exception) {
            $backendConfig = [];
        }

        $loginLogo = trim((string)($backendConfig['loginLogo'] ?? ''));
        $loginLogoAlt = trim((string)($backendConfig['loginLogoAlt'] ?? ''));
        $highlightColor = trim((string)($backendConfig['loginHighlightColor'] ?? ''));
        $backgroundImage = trim((string)($backendConfig['loginBackgroundImage'] ?? ''));
        $footnote = trim(strip_tags((string)($backendConfig['loginFootnote'] ?? '')));

        $logoAlt = $loginLogoAlt !== '' ? $loginLogoAlt : 'TYPO3 CMS';
        $logoHtml = $this->buildLogoHtml($loginLogo, $logoAlt);
        $backgroundUrl = $backgroundImage !== '' ? $this->resolveFileUrl($backgroundImage) : '';

        return [
            'logoHtml' => $logoHtml,
            'highlightColor' => $highlightColor,
            'backgroundUrl' => $backgroundUrl,
            'footnote' => $footnote,
            'backendCssUrl' => $this->resolveFileUrl('EXT:backend/Resources/Public/Css/backend.css'),
            'webfontsCssUrl' => $this->resolveFileUrl('EXT:backend/Resources/Public/Css/webfonts.css'),
            'customCssUrls' => $this->resolveCustomBackendStylesheets(),
        ];
    }

    /**
     * Build logo HTML: inline SVGs (so currentColor works), <img> for everything else.
     */
    private function buildLogoHtml(string $loginLogo, string $alt): string
    {
        $defaultLogo = 'EXT:core/Resources/Public/Images/typo3_variable.svg';
        $logoPath = $loginLogo !== '' ? $loginLogo : $defaultLogo;
        $absolutePath = GeneralUtility::getFileAbsFileName($logoPath);
        if ($absolutePath === '' || !file_exists($absolutePath)) {
            $absolutePath = GeneralUtility::getFileAbsFileName($defaultLogo);
        }
        if ($absolutePath === '' || !file_exists($absolutePath)) {
            return '';
        }

        if (str_ends_with(strtolower($absolutePath), '.svg')) {
            $svgContent = $this->parseInlineSvg($absolutePath);
            if ($svgContent !== null) {
                return $svgContent;
            }
        }

        $url = htmlspecialchars(PathUtility::getAbsoluteWebPath($absolutePath), ENT_QUOTES | ENT_HTML5);
        $altAttr = htmlspecialchars($alt, ENT_QUOTES | ENT_HTML5);
        return '<img src="' . $url . '" alt="' . $altAttr . '">';
    }

    /**
     * Parse and clean SVG for inline use, mirroring LoginLogoViewHelper::parseSvg().
     */
    private function parseInlineSvg(string $absolutePath): ?string
    {
        $svgContent = file_get_contents($absolutePath);
        if ($svgContent === false) {
            return null;
        }

        $domXml = new \DOMDocument();
        if (!$domXml->loadXML($svgContent)) {
            return null;
        }

        $svgElement = $domXml->documentElement;
        if ($svgElement === null) {
            return null;
        }

        // Remove xmlns (not needed in HTML5) and version attribute
        $svgElement->removeAttributeNS('http://www.w3.org/2000/svg', '');
        if ($svgElement->hasAttribute('version')) {
            $svgElement->removeAttribute('version');
        }
        // Ensure viewBox exists for proper scaling
        if (!$svgElement->hasAttribute('viewBox') && $svgElement->hasAttribute('width') && $svgElement->hasAttribute('height')) {
            $svgElement->setAttribute('viewBox', sprintf('0 0 %d %d', (int)$svgElement->getAttribute('width'), (int)$svgElement->getAttribute('height')));
        }
        $svgElement->setAttribute('aria-hidden', 'true');

        return $domXml->saveXML($svgElement);
    }

    /**
     * Resolves CSS files from $GLOBALS['TYPO3_CONF_VARS']['BE']['stylesheets'].
     * Since ext_tables.php is not loaded during frontend requests, we also scan
     * active packages' ext_tables.php for BE/stylesheets registrations.
     *
     * @return list<string>
     */
    private function resolveCustomBackendStylesheets(): array
    {
        $stylesheets = $GLOBALS['TYPO3_CONF_VARS']['BE']['stylesheets'] ?? [];

        // In frontend context, ext_tables.php hasn't run — scan packages manually
        $packageManager = GeneralUtility::makeInstance(PackageManager::class);
        foreach ($packageManager->getActivePackages() as $package) {
            $extTablesPath = $package->getPackagePath() . 'ext_tables.php';
            if (!file_exists($extTablesPath)) {
                continue;
            }
            $content = file_get_contents($extTablesPath);
            if ($content === false) {
                continue;
            }
            if (preg_match_all(
                '/\$GLOBALS\s*\[\s*[\'"]TYPO3_CONF_VARS[\'"]\s*\]\s*\[\s*[\'"]BE[\'"]\s*\]\s*\[\s*[\'"]stylesheets[\'"]\s*\]\s*\[\s*[\'"]([^"\']+)[\'"]\s*\]\s*=\s*[\'"]([^"\']+)[\'"]/',
                $content,
                $matches
            )) {
                foreach ($matches[1] as $i => $key) {
                    $stylesheets[$key] = $matches[2][$i];
                }
            }
        }

        return $this->resolveStylesheetPaths($stylesheets);
    }

    /**
     * @param array<string, string> $stylesheets
     * @return list<string>
     */
    private function resolveStylesheetPaths(array $stylesheets): array
    {
        $urls = [];
        foreach ($stylesheets as $path) {
            $path = (string)$path;
            if (str_starts_with($path, 'PKG:')) {
                $remainder = substr($path, 4);
                $parts = explode(':', $remainder, 2);
                if (count($parts) !== 2) {
                    continue;
                }
                $segments = explode('/', $parts[0]);
                $extKey = str_replace('-', '_', end($segments));
                $path = 'EXT:' . $extKey . '/' . $parts[1];
            }
            $absolutePath = GeneralUtility::getFileAbsFileName($path);
            if ($absolutePath === '') {
                continue;
            }
            if (is_dir($absolutePath)) {
                $cssFiles = GeneralUtility::getFilesInDir($absolutePath, 'css');
                foreach ($cssFiles as $cssFile) {
                    $urls[] = PathUtility::getAbsoluteWebPath($absolutePath . '/' . $cssFile);
                }
            } elseif (file_exists($absolutePath)) {
                $urls[] = PathUtility::getAbsoluteWebPath($absolutePath);
            }
        }
        return $urls;
    }

    private function resolveFileUrl(string $path): string
    {
        if ($path === '') {
            return '';
        }
        $absolutePath = GeneralUtility::getFileAbsFileName($path);
        if ($absolutePath === '' || !file_exists($absolutePath)) {
            return '';
        }
        return PathUtility::getAbsoluteWebPath($absolutePath);
    }

    /**
     * Generates the same inline CSS as AuthenticationStyleInformation::getHighlightColorStyles().
     * v12 uses simple background-color, v13+ uses CSS custom properties with relative colors.
     */
    private function buildHighlightColorCss(string $color): string
    {
        if ($color === '') {
            return '';
        }
        $color = GeneralUtility::sanitizeCssVariableValue($color);

        if ((new Typo3Version())->getMajorVersion() < 13) {
            return '
                .btn-login.disabled, .btn-login[disabled], fieldset[disabled] .btn-login,
                .btn-login.disabled:hover, .btn-login[disabled]:hover, fieldset[disabled] .btn-login:hover,
                .btn-login.disabled:focus, .btn-login[disabled]:focus, fieldset[disabled] .btn-login:focus,
                .btn-login.disabled.focus, .btn-login[disabled].focus, fieldset[disabled] .btn-login.focus,
                .btn-login.disabled:active, .btn-login[disabled]:active, fieldset[disabled] .btn-login:active,
                .btn-login.disabled.active, .btn-login[disabled].active, fieldset[disabled] .btn-login.active,
                .btn-login:hover, .btn-login:focus, .btn-login:active,
                .btn-login:active:hover, .btn-login:active:focus,
                .btn-login { background-color: ' . $color . '; }
                .card-login .card-footer { border-color: ' . $color . '; }
            ';
        }

        return '
            .typo3-login {
                --typo3-login-highlight: ' . $color . ';
            }
            .btn-login {
                --typo3-btn-color: #fff;
                --typo3-btn-bg: ' . $color . ';
                --typo3-btn-border-color: hsl(from ' . $color . ' h s calc(l - 5));
                --typo3-btn-hover-color: #fff;
                --typo3-btn-hover-bg: hsl(from ' . $color . ' h s calc(l - 3));
                --typo3-btn-hover-border-color: hsl(from ' . $color . ' h s calc(l - 8));
                --typo3-btn-focus-color: #fff;
                --typo3-btn-focus-bg: hsl(from ' . $color . ' h s calc(l - 6));
                --typo3-btn-focus-border-color: hsl(from ' . $color . ' h s calc(l - 11));
                --typo3-btn-disabled-color: #fff;
                --typo3-btn-disabled-bg: ' . $color . ';
                --typo3-btn-disabled-border-color: hsl(from ' . $color . ' h s calc(l - 5));
            }
            .card-login .card-footer { border-color: ' . $color . '; }
        ';
    }

    /**
     * Generates the same inline CSS as AuthenticationStyleInformation::getBackgroundImageStyles().
     */
    private function buildBackgroundImageCss(string $backgroundUrl): string
    {
        if ($backgroundUrl === '') {
            return '';
        }
        $backgroundUrl = GeneralUtility::sanitizeCssVariableValue($backgroundUrl);
        return '
            .typo3-login-carousel-control.right,
            .typo3-login-carousel-control.left,
            .card-login { border: 0; }
            .typo3-login { background-image: url("' . $backgroundUrl . '"); }
            .typo3-login-footnote { background-color: #000000; color: #ffffff; }
        ';
    }

    /**
     * @param array{logoHtml: string, highlightColor: string, backgroundUrl: string, footnote: string, backendCssUrl: string, webfontsCssUrl: string, customCssUrls: list<string>} $config
     * @param array{pageTitle: string, heading: string, description: string, buttonLabel: string, hint: string, langCode: string} $labels
     */
    private function renderLoginPage(string $backendUrl, array $config, array $labels): string
    {
        $backendUrl = htmlspecialchars($backendUrl, ENT_QUOTES | ENT_HTML5);
        $logoHtml = $config['logoHtml'];
        $backendCssUrl = htmlspecialchars($config['backendCssUrl'], ENT_QUOTES | ENT_HTML5);
        $webfontsCssUrl = htmlspecialchars($config['webfontsCssUrl'], ENT_QUOTES | ENT_HTML5);

        $customCssLinks = '';
        foreach ($config['customCssUrls'] as $cssUrl) {
            $cssUrl = htmlspecialchars($cssUrl, ENT_QUOTES | ENT_HTML5);
            $customCssLinks .= "\n    " . '<link rel="stylesheet" href="' . $cssUrl . '">';
        }

        $inlineCss = $this->buildHighlightColorCss($config['highlightColor'])
            . $this->buildBackgroundImageCss($config['backgroundUrl']);

        $footnoteHtml = '';
        if ($config['footnote'] !== '') {
            $footnoteHtml = '<aside class="typo3-login-footnote"><p>' . nl2br(htmlspecialchars($config['footnote'], ENT_QUOTES | ENT_HTML5)) . '</p></aside>';
        }

        $langCode = htmlspecialchars($labels['langCode'], ENT_QUOTES | ENT_HTML5);
        $pageTitle = htmlspecialchars($labels['pageTitle'], ENT_QUOTES | ENT_HTML5);
        $heading = htmlspecialchars($labels['heading'], ENT_QUOTES | ENT_HTML5);
        $description = htmlspecialchars($labels['description'], ENT_QUOTES | ENT_HTML5);
        $buttonLabel = htmlspecialchars($labels['buttonLabel'], ENT_QUOTES | ENT_HTML5);
        $hint = htmlspecialchars($labels['hint'], ENT_QUOTES | ENT_HTML5);

        return <<<HTML
<!DOCTYPE html>
<html lang="{$langCode}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{$pageTitle}</title>
    <link rel="stylesheet" href="{$webfontsCssUrl}">
    <link rel="stylesheet" href="{$backendCssUrl}">{$customCssLinks}
    <style>{$inlineCss}
        .typo3-login-hint { font-size: var(--typo3-font-size-small, .875rem); opacity: .65; }
        .btn-login.d-block { text-align: center; }
    </style>
</head>
<body>
    <div class="typo3-login">
        <div class="typo3-login-inner">
            <div class="typo3-login-container">
                <div class="typo3-login-wrap">
                    <div class="card card-login">
                        <header class="card-heading">
                            <div class="typo3-login-logo">
                                {$logoHtml}
                            </div>
                        </header>
                        <main class="card-body">
                            <p><strong>{$heading}</strong></p>
                            <p>{$description}</p>
                            <div class="form-group d-grid mb-2">
                                <a href="{$backendUrl}" target="_blank" rel="noopener" class="btn btn-login d-block">{$buttonLabel}</a>
                            </div>
                            <p class="typo3-login-hint">{$hint}</p>
                        </main>
                        <footer class="card-footer">
                            <div class="typo3-login-copyright-wrap">
                                <span>Backend User Section Login<br>made with &hearts; by <a href="https://b13.com/_redirect/698e05f0072da833882605" target="_blank" rel="noopener">b13</a></span>
                            </div>
                        </footer>
                    </div>
                </div>
            </div>
            {$footnoteHtml}
        </div>
    </div>
    <script>
        (function() {
            var hiddenAt = null;
            document.addEventListener("visibilitychange", function() {
                if (document.hidden) {
                    hiddenAt = Date.now();
                } else if (hiddenAt && (Date.now() - hiddenAt > 3000)) {
                    window.location.reload();
                }
            });
        })();
    </script>
</body>
</html>
HTML;
    }
}
