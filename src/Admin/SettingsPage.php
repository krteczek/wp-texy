<?php

declare(strict_types=1);

namespace WpTexy\Admin;

use InvalidArgumentException;
use WpTexy\Cache;
use WpTexy\Plugin;
use WpTexy\Settings;

defined('ABSPATH') || exit;

/**
 * Settings admin page.
 *
 * Default values live in code; only deviations are edited here.
 * Besides saving, settings can be reset, exported and imported,
 * and the cache can be cleared.
 */
final class SettingsPage
{
    private const PAGE = 'wp-texy';

    private const CAPABILITY = 'manage_options';

    public function __construct(
        private readonly Plugin $plugin,
        private readonly Settings $settings,
        private readonly Cache $cache,
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_wp_texy_settings', [$this, 'handle']);

        if (defined('WP_TEXY_FILE')) {
            add_filter('plugin_action_links_' . plugin_basename(WP_TEXY_FILE), [$this, 'actionLinks']);
        }
    }

    /**
     * Settings link in the plugin list, so the owner can actually
     * find the opt-in toggles (such as comments).
     *
     * @param array<string, string> $links
     * @return array<string, string>
     */
    public function actionLinks(array $links): array
    {
        $settings = sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('options-general.php?page=' . self::PAGE)),
            esc_html__('Settings', 'wp-texy'),
        );

        return ['settings' => $settings] + $links;
    }

    public function addPage(): void
    {
        add_options_page(
            __('WP Texy!', 'wp-texy'),
            __('WP Texy!', 'wp-texy'),
            self::CAPABILITY,
            self::PAGE,
            [$this, 'render'],
        );
    }

    public function handle(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'wp-texy'));
        }

        check_admin_referer('wp_texy_settings');

        $action = isset($_POST['wp_texy_action']) && is_string($_POST['wp_texy_action'])
            ? $_POST['wp_texy_action']
            : 'save';
        $notice = 'saved';

        switch ($action) {
            case 'reset':
                $this->settings->reset();
                $this->invalidate();
                $notice = 'reset';
                break;

            case 'rebuild':
                $rebuiltCount = $this->plugin->rebuildCache();
                $notice = 'rebuilt';
                break;

            case 'import':
                $json = isset($_POST['wp_texy_import']) && is_string($_POST['wp_texy_import'])
                    ? wp_unslash($_POST['wp_texy_import'])
                    : '';

                try {
                    $this->settings->import($json);
                    $this->invalidate();
                    $notice = 'imported';
                } catch (InvalidArgumentException) {
                    $notice = 'invalid';
                }

                break;

            default:
                $types = isset($_POST['post_types']) && is_array($_POST['post_types'])
                    ? wp_unslash($_POST['post_types'])
                    : [];

                $this->settings->update([
                    'post_types' => $types,
                    'comments' => isset($_POST['comments']),
                    'terms' => isset($_POST['terms']),
                    'heading_top' => isset($_POST['heading_top']) ? (int) $_POST['heading_top'] : 2,
                    'typography' => isset($_POST['typography']),
                    'hyphenation' => isset($_POST['hyphenation']),
                    'excerpt_words' => isset($_POST['excerpt_words']) ? (int) $_POST['excerpt_words'] : 55,
                ]);

                $this->invalidate();
        }

        $redirect = admin_url('options-general.php?page=' . self::PAGE . '&wp-texy-notice=' . $notice);

        if (isset($rebuiltCount)) {
            $redirect .= '&wp-texy-count=' . $rebuiltCount;
        }

        wp_safe_redirect($redirect);
        exit;
    }

    public function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            return;
        }

        $values = $this->settings->all();
        $selectedTypes = is_array($values['post_types']) ? $values['post_types'] : [];
        $postTypes = get_post_types(['public' => true], 'names');
        $notice = isset($_GET['wp-texy-notice']) && is_string($_GET['wp-texy-notice'])
            ? sanitize_key($_GET['wp-texy-notice'])
            : '';

        echo '<div class="wrap"><h1>' . esc_html__('WP Texy!', 'wp-texy') . '</h1>';

        $messages = [
            'saved' => __('Settings saved.', 'wp-texy'),
            'reset' => __('Default settings restored.', 'wp-texy'),
            // render() fills in the count from the parameter; without it, no count is claimed.
            'rebuilt' => __('Cache rebuilt.', 'wp-texy'),
            'imported' => __('Settings imported.', 'wp-texy'),
            'invalid' => __('Import failed: this is not valid JSON.', 'wp-texy'),
        ];

        if (isset($messages[$notice])) {
            $message = $messages[$notice];

            if ($notice === 'rebuilt' && isset($_GET['wp-texy-count']) && is_string($_GET['wp-texy-count'])) {
                $count = max(0, (int) $_GET['wp-texy-count']);
                $message = sprintf(
                    /* translators: %d: number of posts with a rebuilt cache */
                    _n('Cache rebuilt for %d post.', 'Cache rebuilt for %d posts.', $count, 'wp-texy'),
                    $count,
                );
            }

            echo '<div class="notice notice-success"><p>' . esc_html($message) . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="wp_texy_settings">';
        wp_nonce_field('wp_texy_settings');

        echo '<h2>' . esc_html__('Texy content types', 'wp-texy') . '</h2><fieldset>';

        foreach ($postTypes as $type) {
            printf(
                '<label><input type="checkbox" name="post_types[]" value="%1$s"%2$s> %3$s</label><br>',
                esc_attr($type),
                in_array($type, $selectedTypes, true) ? ' checked="checked"' : '',
                esc_html($type),
            );
        }

        echo '</fieldset>';
        echo '<p class="description">' . esc_html__('Removing a post type does not unflag existing Texy posts: they keep rendering as Texy, but the block editor returns for them and edits of the fallback HTML are overwritten from the stored source. Convert or delete such posts before removing their type.', 'wp-texy') . '</p>';

        echo '<h2>' . esc_html__('Additional content', 'wp-texy') . '</h2>';

        printf(
            '<p><label><input type="checkbox" name="comments" value="1"%s> %s</label></p>',
            $values['comments'] === true ? ' checked="checked"' : '',
            esc_html__('Process comments as Texy', 'wp-texy'),
        );

        printf(
            '<p><label><input type="checkbox" name="terms" value="1"%s> %s</label></p>',
            $values['terms'] === true ? ' checked="checked"' : '',
            esc_html__('Process term descriptions as Texy (all taxonomies)', 'wp-texy'),
        );

        echo '<h2>' . esc_html__('Rendering', 'wp-texy') . '</h2>';

        echo '<p><label>' . esc_html__('Highest heading level in content', 'wp-texy') . ' ';
        echo '<select name="heading_top">';

        for ($level = 1; $level <= 6; $level++) {
            printf(
                '<option value="%1$d"%2$s>H%1$d</option>',
                $level,
                (int) $values['heading_top'] === $level ? ' selected="selected"' : '',
            );
        }

        echo '</select></label></p>';

        printf(
            '<p><label><input type="checkbox" name="typography" value="1"%s> %s</label></p>',
            $values['typography'] === true ? ' checked="checked"' : '',
            esc_html__('Typography (quotes, dashes)', 'wp-texy'),
        );

        printf(
            '<p><label><input type="checkbox" name="hyphenation" value="1"%s> %s</label></p>',
            $values['hyphenation'] === true ? ' checked="checked"' : '',
            esc_html__('Hyphenation of long words', 'wp-texy'),
        );

        printf(
            '<p><label>%s <input type="number" name="excerpt_words" min="1" max="200" value="%d"></label></p>',
            esc_html__('Excerpt length (words)', 'wp-texy'),
            (int) $values['excerpt_words'],
        );

        echo '<p class="submit">';
        echo '<button type="submit" name="wp_texy_action" value="save" class="button button-primary">'
            . esc_html__('Save', 'wp-texy') . '</button> ';
        echo '<button type="submit" name="wp_texy_action" value="reset" class="button">'
            . esc_html__('Restore defaults', 'wp-texy') . '</button> ';
        echo '<button type="submit" name="wp_texy_action" value="rebuild" class="button">'
            . esc_html__('Rebuild cache', 'wp-texy') . '</button>';
        echo '</p>';

        echo '<h2>' . esc_html_x('Import', 'heading', 'wp-texy') . '</h2>';
        echo '<p><textarea name="wp_texy_import" rows="6" class="large-text code"></textarea></p>';
        echo '<p><button type="submit" name="wp_texy_action" value="import" class="button">'
            . esc_html_x('Import', 'button', 'wp-texy') . '</button></p>';

        echo '</form>';

        echo '<h2>' . esc_html_x('Export', 'heading', 'wp-texy') . '</h2>';
        echo '<textarea readonly rows="10" class="large-text code">'
            . esc_textarea($this->settings->export()) . '</textarea>';
        echo '</div>';
    }

    private function invalidate(): void
    {
        $this->cache->bumpEpoch();
    }
}
