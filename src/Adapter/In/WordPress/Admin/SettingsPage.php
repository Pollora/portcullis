<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Closure;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;

/**
 * Settings > Secure login: a page holding a container for the compiled screen.
 *
 * On a multisite it is in the network administration. The compiled files are in
 * the package, outside the web root of Bedrock and Pollora, so they are sent from
 * here, to who may see the screen and to nobody else.
 */
final class SettingsPage
{
    public const string PAGE = 'portcullis';

    private const string HANDLE = 'portcullis-settings';

    private const string ASSET_PARAMETER = 'portcullis-asset';

    /**
     * `admin.php?action=…`, so that nothing runs on other requests.
     */
    private const string ASSET_ACTION = 'portcullis_asset';

    /**
     * The only files sent, with their type.
     */
    private const array ASSETS = [
        'index.js' => 'application/javascript; charset=UTF-8',
        'style-index.css' => 'text/css; charset=UTF-8',
        'style-index-rtl.css' => 'text/css; charset=UTF-8',
    ];

    private ?string $screen = null;

    /**
     * @param  Closure(): never  $exit  Ends the request once a file is sent.
     */
    public function __construct(
        private readonly HookRegistrarPort $hooks,
        private readonly Closure $exit,
        private readonly string $assets = __DIR__.'/../../../../../assets/admin',
    ) {}

    public function register(): void
    {
        $this->hooks->addAction(is_multisite() ? 'network_admin_menu' : 'admin_menu', [$this, 'menu'], 10, 0);
        $this->hooks->addAction('admin_enqueue_scripts', [$this, 'enqueue'], 10, 1);
        $this->hooks->addAction('admin_action_'.self::ASSET_ACTION, [$this, 'send'], 10, 0);
    }

    /**
     * @internal Hooked on `admin_menu` and `network_admin_menu`.
     */
    public function menu(): void
    {
        $title = __('Secure login', 'portcullis');
        $screen = add_submenu_page(is_multisite() ? 'settings.php' : 'options-general.php', $title, $title, SettingsAccess::capability(), self::PAGE, [$this, 'render']);

        $this->screen = is_string($screen) ? $screen : null;
    }

    /**
     * @internal Callback of the page.
     */
    public function render(): void
    {
        // The screen draws its own header; notices of other plugins stay above it.
        echo '<div class="wrap"><h1 class="screen-reader-text">'.esc_html__('Secure login', 'portcullis').'</h1><hr class="wp-header-end">'
            .'<div id="'.esc_attr(self::HANDLE).'"></div>'
            .'<noscript><p>'.esc_html__('This screen needs JavaScript. The same settings can be written in the environment or the configuration file.', 'portcullis').'</p></noscript></div>';
    }

    /**
     * @internal Hooked on `admin_enqueue_scripts`.
     */
    public function enqueue(string $hook): void
    {
        if ($this->screen === null || $hook !== $this->screen) {
            return;
        }

        $asset = is_file($this->assets.'/index.asset.php') ? include $this->assets.'/index.asset.php' : null;

        if (! is_array($asset)) {
            return;
        }

        $version = is_string($asset['version'] ?? null) ? $asset['version'] : 'dev';
        $dependencies = is_array($asset['dependencies'] ?? null) ? array_values(array_filter($asset['dependencies'], static fn (mixed $handle): bool => is_string($handle) && $handle !== '')) : [];

        wp_enqueue_script(self::HANDLE, $this->url('index.js', $version), $dependencies, $version, true);
        wp_add_inline_script(self::HANDLE, 'window.portcullisSettings = '.wp_json_encode(['strings' => SettingsView::strings()], JSON_HEX_TAG).';', 'before');
        wp_enqueue_style(self::HANDLE, $this->url(is_rtl() ? 'style-index-rtl.css' : 'style-index.css', $version), ['wp-components'], $version);
    }

    /**
     * Sends one of the compiled files.
     *
     * @internal Hooked on `admin_action_portcullis_asset`.
     */
    public function send(): void
    {
        $name = $_GET[self::ASSET_PARAMETER] ?? null;

        if (! SettingsAccess::allowed()) {
            wp_die(esc_html__('You are not allowed to see this file.', 'portcullis'), '', ['response' => 403]);
        }

        // The path is built from the list, never from the name that came with the request.
        foreach (self::ASSETS as $file => $type) {
            $path = $this->assets.'/'.$file;

            if ($file === $name && is_file($path)) {
                header('Content-Type: '.$type);
                header('X-Content-Type-Options: nosniff');
                // The address holds the version of the file: it never changes under it.
                header('Cache-Control: private, max-age=31536000, immutable');
                readfile($path);

                ($this->exit)();
            }
        }

        status_header(404);
        ($this->exit)();
    }

    private function url(string $file, string $version): string
    {
        $base = is_multisite() ? network_admin_url('admin.php') : admin_url('admin.php');

        return add_query_arg(['action' => self::ASSET_ACTION, self::ASSET_PARAMETER => $file, 'ver' => $version], $base);
    }
}
