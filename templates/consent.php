<?php
/**
 * The consent screen.
 *
 * @var array<string,string> $params
 * @var array<string,mixed>  $identity
 * @var \WP_User|false       $user
 * @var array<string,array{label:string,description:string,sensitive:bool}> $all
 * @var list<string>         $requested
 * @var list<string>         $grantable
 * @var string               $site
 * @var string               $icon
 * @var string               $nonce
 * @var array<string,array{label:string,seconds:int}> $lifetimes
 * @var string               $action
 * @var string               $logout
 */
defined('ABSPATH') || exit;
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html(sprintf(/* translators: %s: app name */ __('Connect %s', 'concierge'), $identity['name'])); ?></title>
<?php include __DIR__ . '/consent-style.php'; ?>
</head>
<body>
<main>
    <div class="site">
        <?php if ($icon) : ?><img src="<?php echo esc_url($icon); ?>" alt=""><?php endif; ?>
        <span><?php echo esc_html($site); ?></span>
    </div>
    <form class="card" method="post" action="<?php echo esc_url($action); ?>">
        <div class="client">
            <?php if ($identity['logo']) : ?><img src="<?php echo esc_url($identity['logo']); ?>" alt=""><?php endif; ?>
            <div>
                <h1><?php echo esc_html(sprintf(/* translators: 1: app name, 2: site name */ __('%1$s wants to work on %2$s', 'concierge'), $identity['name'], $site)); ?></h1>
                <?php if ($identity['verified']) : ?>
                    <span class="badge ok">✓ <?php echo esc_html($identity['local'] && $identity['vendor'] === '' ? __('App on this computer', 'concierge') : sprintf(/* translators: %s: company */ __('Verified: %s', 'concierge'), $identity['vendor'])); ?></span>
                <?php else : ?>
                    <span class="badge warn"><?php esc_html_e('Not verified', 'concierge'); ?></span>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$identity['verified']) : ?>
            <p class="notice"><?php esc_html_e('Concierge cannot confirm who runs this app. Continue only if you started this connection yourself and you trust where it sends you.', 'concierge'); ?></p>
        <?php endif; ?>

        <p class="muted">
            <?php
            /* translators: %s: where the app sends the person back */
            echo esc_html(sprintf(__('It will send you back to: %s', 'concierge'), implode(', ', $identity['hosts'])));
            ?>
        </p>
        <p class="muted">
            <?php
            /* translators: %s: user display name */
            echo esc_html(sprintf(__('It will act as you, %s, and can never do more than your account can.', 'concierge'), $user ? $user->display_name : ''));
            ?>
            <a href="<?php echo esc_url($logout); ?>"><?php esc_html_e('Not you?', 'concierge'); ?></a>
        </p>

        <fieldset>
            <legend><?php esc_html_e('Allow it to', 'concierge'); ?></legend>
            <p class="muted"><?php esc_html_e('Permissions marked sensitive are off until you tick them.', 'concierge'); ?></p>
            <?php foreach ($requested as $scope) :
                if (!isset($all[$scope])) {
                    continue;
                }
                $can = in_array($scope, $grantable, true);
                $id = 'scope-' . sanitize_html_class(str_replace(':', '-', $scope));
                ?>
                <label class="scope<?php echo $can ? '' : ' disabled'; ?>" for="<?php echo esc_attr($id); ?>">
                    <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="scopes[]" value="<?php echo esc_attr($scope); ?>" <?php checked($can && !$all[$scope]['sensitive']); ?> <?php disabled(!$can); ?>>
                    <span>
                        <strong><?php echo esc_html($all[$scope]['label']); ?><?php if ($all[$scope]['sensitive']) : ?><span class="sensitive"><?php esc_html_e('sensitive', 'concierge'); ?></span><?php endif; ?></strong>
                        <span class="muted"><?php echo esc_html($can ? $all[$scope]['description'] : __('Your account cannot do this, so the app cannot either.', 'concierge')); ?></span>
                    </span>
                </label>
            <?php endforeach; ?>
        </fieldset>

        <label for="lifetime"><strong><?php esc_html_e('Keep this connection for', 'concierge'); ?></strong></label>
        <select id="lifetime" name="lifetime">
            <?php foreach ($lifetimes as $key => $lifetime) : ?>
                <option value="<?php echo esc_attr($key); ?>" <?php selected($key, '90d'); ?>><?php echo esc_html($lifetime['label']); ?></option>
            <?php endforeach; ?>
        </select>

        <input type="hidden" name="_concierge_nonce" value="<?php echo esc_attr($nonce); ?>">
        <div class="actions">
            <button type="submit" name="decision" value="deny"><?php esc_html_e('Cancel', 'concierge'); ?></button>
            <button type="submit" name="decision" value="allow" class="primary"><?php esc_html_e('Allow', 'concierge'); ?></button>
        </div>
    </form>
    <footer><?php esc_html_e('Every action is logged and can be undone. Disconnect any time from your profile, under AI connections.', 'concierge'); ?></footer>
</main>
</body>
</html>
