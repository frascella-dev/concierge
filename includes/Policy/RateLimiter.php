<?php

/**
 * Calls per minute, per connection: a runaway agent stops at the limit, not at the server's.
 *
 * A fixed one-minute window counted in the object cache when there is a persistent one,
 * in a transient otherwise. WP-CLI and the admin's tool runner are not limited.
 */

declare(strict_types=1);

namespace Concierge\Policy;

use Concierge\Connection;
use Concierge\Settings;
use WP_Error;

final class RateLimiter
{
    public static function hit(Connection $connection): bool|WP_Error
    {
        $limit = (int) Settings::get('rate_limit');
        if ($limit <= 0 || in_array($connection->channel, ['cli', 'admin'], true)) {
            return true;
        }
        $who = $connection->grant_id > 0 ? 'g' . $connection->grant_id : 'u' . $connection->user_id;
        $window = (int) floor(time() / MINUTE_IN_SECONDS);
        $key = 'concierge_rl_' . $who . '_' . $window;

        if (wp_using_ext_object_cache()) {
            wp_cache_add($key, 0, 'concierge', MINUTE_IN_SECONDS * 2);
            $count = (int) wp_cache_incr($key, 1, 'concierge');
        } else {
            $count = (int) get_transient($key) + 1;
            set_transient($key, $count, MINUTE_IN_SECONDS * 2);
        }

        if ($count > $limit) {
            $retry = MINUTE_IN_SECONDS - (time() % MINUTE_IN_SECONDS);
            return new WP_Error('rate_limited', sprintf(
                /* translators: 1: calls per minute, 2: seconds */
                __('Too many calls: this site allows %1$d per minute for each connection. Try again in %2$d seconds.', 'concierge'),
                $limit,
                $retry
            ), ['status' => 429, 'retry_after' => $retry]);
        }
        return true;
    }
}
