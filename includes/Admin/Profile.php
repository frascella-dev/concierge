<?php

/**
 * "AI connections" on the user profile: the apps a person connected, disconnecting them,
 * and personal tokens for clients that take a fixed header (scripts, Claude's static headers).
 *
 * A new personal token is shown once, right after it is created, and never again.
 */

declare(strict_types=1);

namespace Concierge\Admin;

use Concierge\Mcp\Endpoint;
use Concierge\OAuth\Consent;
use Concierge\OAuth\Grants;
use Concierge\OAuth\Tokens;
use Concierge\Policy\Access;
use Concierge\Policy\Scopes;

final class Profile
{
    public static function boot(): void
    {
        add_action('show_user_profile', [self::class, 'render']);
        add_action('edit_user_profile', [self::class, 'render']);
        add_action('personal_options_update', [self::class, 'save']);
        add_action('edit_user_profile_update', [self::class, 'save']);
        add_action('admin_post_concierge_revoke', [self::class, 'revoke']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    public static function render(\WP_User $user): void
    {
        if (!Access::user_can_connect($user->ID) && !current_user_can('manage_options')) {
            return;
        }
        $grants = Grants::for_user($user->ID);
        $all = Scopes::all();
        $own = $user->ID === get_current_user_id();
        ?>
        <h2 id="concierge-connections"><?php esc_html_e('AI connections', 'concierge'); ?></h2>
        <p class="description">
            <?php
            /* translators: %s: MCP endpoint URL */
            echo wp_kses(sprintf(__('Apps like Claude and ChatGPT connect at %s and act with this account\'s permissions.', 'concierge'), '<code>' . esc_html(Endpoint::url()) . '</code>'), ['code' => []]);
            ?>
        </p>
        <?php if ($grants === []) : ?>
            <p><?php esc_html_e('No apps are connected.', 'concierge'); ?></p>
        <?php else : ?>
            <table class="widefat striped" style="max-width:980px">
                <thead><tr>
                    <th><?php esc_html_e('App', 'concierge'); ?></th>
                    <th><?php esc_html_e('Permissions', 'concierge'); ?></th>
                    <th><?php esc_html_e('Last used', 'concierge'); ?></th>
                    <th><?php esc_html_e('Expires', 'concierge'); ?></th>
                    <th></th>
                </tr></thead>
                <tbody>
                <?php foreach ($grants as $grant) : ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html((string) $grant['client_name']); ?></strong>
                            <?php if ($grant['type'] === 'pat') : ?><br><span class="description"><?php esc_html_e('Personal token', 'concierge'); ?></span><?php endif; ?>
                            <?php if ($grant['type'] === 'oauth' && !$grant['verified']) : ?><br><span class="description"><?php esc_html_e('Not verified', 'concierge'); ?></span><?php endif; ?>
                        </td>
                        <td><?php echo esc_html(implode(', ', array_map(static fn ($s) => $all[$s]['label'] ?? $s, $grant['scopes']))); ?></td>
                        <td><?php echo esc_html($grant['last_used_at'] ? sprintf(/* translators: %s: time ago */ __('%s ago', 'concierge'), human_time_diff((int) strtotime($grant['last_used_at'] . ' UTC'))) : __('Never', 'concierge')); ?></td>
                        <td><?php echo esc_html($grant['expires_at'] ? wp_date(get_option('date_format'), (int) strtotime($grant['expires_at'] . ' UTC')) : __('Never', 'concierge')); ?></td>
                        <td><a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=concierge_revoke&grant=' . $grant['id']), 'concierge_revoke_' . $grant['id'])); ?>"><?php esc_html_e('Disconnect', 'concierge'); ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($own) : ?>
            <h3><?php esc_html_e('New personal token', 'concierge'); ?></h3>
            <p class="description"><?php esc_html_e('For apps that take a fixed header instead of signing in: send it as "Authorization: Bearer <token>". It is shown once.', 'concierge'); ?></p>
            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="concierge_pat_name"><?php esc_html_e('Name', 'concierge'); ?></label></th>
                    <td><input type="text" id="concierge_pat_name" name="concierge_pat_name" class="regular-text" placeholder="<?php esc_attr_e('e.g. Claude Desktop on my laptop', 'concierge'); ?>"></td>
                </tr>
                <tr>
                    <th><label for="concierge_pat_preset"><?php esc_html_e('Permissions', 'concierge'); ?></label></th>
                    <td><select id="concierge_pat_preset" name="concierge_pat_preset">
                        <?php foreach (Scopes::presets() as $key => $preset) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($key, 'writer'); ?>><?php echo esc_html($preset['label'] . ' — ' . $preset['description']); ?></option>
                        <?php endforeach; ?>
                    </select></td>
                </tr>
                <tr>
                    <th><label for="concierge_pat_lifetime"><?php esc_html_e('Expires after', 'concierge'); ?></label></th>
                    <td><select id="concierge_pat_lifetime" name="concierge_pat_lifetime">
                        <?php foreach (Consent::lifetimes() as $key => $lifetime) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($key, '90d'); ?>><?php echo esc_html($lifetime['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="description"><?php esc_html_e('The token is created when you save the profile.', 'concierge'); ?></p></td>
                </tr>
            </table>
            <?php wp_nonce_field('concierge_pat', 'concierge_pat_nonce'); ?>
        <?php endif;
    }

    public static function save(int $user_id): void
    {
        if ($user_id !== get_current_user_id() || empty($_POST['concierge_pat_name'])) {
            return;
        }
        if (!isset($_POST['concierge_pat_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['concierge_pat_nonce'])), 'concierge_pat')) {
            return;
        }
        if (!Access::user_can_connect($user_id)) {
            return;
        }
        $name = sanitize_text_field(wp_unslash($_POST['concierge_pat_name']));
        $preset = sanitize_key(wp_unslash($_POST['concierge_pat_preset'] ?? 'writer'));
        $lifetime = sanitize_key(wp_unslash($_POST['concierge_pat_lifetime'] ?? '90d'));
        $token = self::create_token($user_id, $name, $preset, $lifetime);
        set_transient('concierge_new_token_' . $user_id, $token, 5 * MINUTE_IN_SECONDS);
    }

    /** Creates a personal token; the scopes are the preset's, narrowed to what the role can do. */
    public static function create_token(int $user_id, string $name, string $preset, string $lifetime): string
    {
        $presets = Scopes::presets();
        $scopes = Consent::grantable($presets[$preset]['scopes'] ?? $presets['writer']['scopes'], $user_id);
        $lifetimes = Consent::lifetimes();
        $seconds = $lifetimes[$lifetime]['seconds'] ?? $lifetimes['90d']['seconds'];
        $grant_id = Grants::upsert($user_id, 'pat', '', $name, $scopes, Endpoint::url(), $seconds > 0 ? time() + $seconds : null);
        return Tokens::issue($grant_id, 'pat', $seconds);
    }

    public static function notice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'profile') {
            return;
        }
        $user_id = get_current_user_id();
        $token = get_transient('concierge_new_token_' . $user_id);
        if (!is_string($token)) {
            return;
        }
        delete_transient('concierge_new_token_' . $user_id);
        ?>
        <div class="notice notice-success">
            <p><strong><?php esc_html_e('Your new personal token. Copy it now: it will not be shown again.', 'concierge'); ?></strong></p>
            <p><input type="text" readonly class="large-text code" value="<?php echo esc_attr($token); ?>" onfocus="this.select()"></p>
            <p class="description"><?php echo esc_html(sprintf(/* translators: %s: endpoint URL */ __('Endpoint: %s — header: Authorization: Bearer <token>', 'concierge'), Endpoint::url())); ?></p>
        </div>
        <?php
    }

    public static function revoke(): void
    {
        $id = isset($_GET['grant']) ? absint($_GET['grant']) : 0;
        check_admin_referer('concierge_revoke_' . $id);
        $grant = Grants::get($id);
        if (!$grant) {
            wp_die(esc_html__('That connection does not exist.', 'concierge'));
        }
        if ((int) $grant['user_id'] !== get_current_user_id() && !current_user_can('edit_user', (int) $grant['user_id'])) {
            wp_die(esc_html__('You cannot disconnect this app.', 'concierge'));
        }
        Grants::revoke($id);
        $back = wp_get_referer() ?: admin_url('profile.php');
        wp_safe_redirect(add_query_arg('concierge_disconnected', '1', $back) . '#concierge-connections');
        exit;
    }
}
