<?php

/**
 * The wp-config.php switches behind the most powerful developer tools. Kept out of the
 * settings on purpose: someone who reaches the admin screen cannot turn them on.
 */

declare(strict_types=1);

namespace Concierge\Developer;

use WP_Error;

final class Unlock
{
    /** Writing files, raw options, WP-CLI. */
    public static function developer(): bool
    {
        /** Only for tests and hosting tooling: whether the developer write tools are unlocked. */
        return (bool) apply_filters('concierge_developer_unlocked', defined('CONCIERGE_DEVELOPER') && CONCIERGE_DEVELOPER, 'CONCIERGE_DEVELOPER');
    }

    /** Running PHP code: also needs the developer switch. */
    public static function php_eval(): bool
    {
        return self::developer() && (bool) apply_filters('concierge_developer_unlocked', defined('CONCIERGE_ALLOW_PHP_EVAL') && CONCIERGE_ALLOW_PHP_EVAL, 'CONCIERGE_ALLOW_PHP_EVAL');
    }

    public static function require_developer(): ?WP_Error
    {
        return self::developer() ? null : new WP_Error('concierge_locked', "This tool also needs define( 'CONCIERGE_DEVELOPER', true ); in wp-config.php. Ask the site owner: it cannot be turned on from WordPress.", ['status' => 403]);
    }

    public static function require_php_eval(): ?WP_Error
    {
        return self::php_eval() ? null : new WP_Error('concierge_locked', "Running PHP needs define( 'CONCIERGE_DEVELOPER', true ); and define( 'CONCIERGE_ALLOW_PHP_EVAL', true ); in wp-config.php. Only for development copies of a site.", ['status' => 403]);
    }
}
