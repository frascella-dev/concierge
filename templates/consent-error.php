<?php
/**
 * A consent error the person must read (nothing is sent back to the app).
 *
 * @var string $title
 * @var string $message
 * @var bool   $signed_in
 * @var string $site
 * @var string $icon
 */
defined('ABSPATH') || exit;
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($title); ?></title>
<?php include __DIR__ . '/consent-style.php'; ?>
</head>
<body>
<main>
    <div class="site">
        <?php if ($icon) : ?><img src="<?php echo esc_url($icon); ?>" alt=""><?php endif; ?>
        <span><?php echo esc_html($site); ?></span>
    </div>
    <div class="card">
        <h1><?php echo esc_html($title); ?></h1>
        <p class="muted"><?php echo esc_html($message); ?></p>
        <?php if ($signed_in) : ?>
            <p><a href="<?php echo esc_url(wp_logout_url()); ?>"><?php esc_html_e('Sign in with another account', 'concierge'); ?></a></p>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
