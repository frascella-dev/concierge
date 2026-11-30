<?php

/**
 * Maintenance: caches, scheduled tasks, rewrite rules, a maintenance page.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Audit\ChangeSet;
use Concierge\Site\Maintenance;

return [
    'cache-flush' => [
        'label' => 'Clear caches',
        'description' => 'Empties the object cache and the page caches of the caching plugins that are active (WP Rocket, W3 Total Cache, LiteSpeed, SiteGround, WP Super Cache, WP Fastest Cache, Autoptimize, Breeze, Hummingbird) and Elementor\'s CSS. Use after changes that do not show up.',
        'scope' => 'site:manage',
        'idempotent' => true,
        'capability' => 'manage_options',
        'execute' => static fn (array $in): array => ['cleared' => Maintenance::flush_caches()],
    ],

    'cron-list' => [
        'label' => 'Scheduled tasks',
        'description' => 'WordPress\'s scheduled tasks (cron): what runs, when next, how often. Overdue tasks hint that cron is not running.',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'manage_options',
        'input' => ['hook' => ['type' => 'string', 'description' => 'Only tasks whose hook contains this.']],
        'execute' => static function (array $in): array {
            $out = [];
            $overdue = 0;
            foreach ((array) _get_cron_array() as $time => $hooks) {
                foreach ((array) $hooks as $hook => $events) {
                    if (!empty($in['hook']) && !str_contains((string) $hook, (string) $in['hook'])) {
                        continue;
                    }
                    foreach ((array) $events as $event) {
                        $late = $time < time() - 10 * MINUTE_IN_SECONDS;
                        $overdue += $late ? 1 : 0;
                        $out[] = array_filter([
                            'hook' => $hook,
                            'next' => gmdate('c', (int) $time),
                            'schedule' => $event['schedule'] ?: 'once',
                            'overdue' => $late ?: null,
                            'args' => count((array) $event['args']) ?: null,
                        ], static fn ($v) => $v !== null);
                    }
                }
            }
            return ['tasks' => array_slice($out, 0, 200), 'total' => count($out), 'overdue' => $overdue, 'wp_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON];
        },
    ],

    'cron-run' => [
        'label' => 'Run a scheduled task now',
        'description' => 'Runs the next scheduled event of a hook right away (it stays scheduled for its next time).',
        'scope' => 'site:manage',
        'capability' => 'manage_options',
        'input' => ['hook' => ['type' => 'string', 'minLength' => 1]],
        'required' => ['hook'],
        'execute' => static function (array $in): array|WP_Error {
            $hook = (string) $in['hook'];
            $event = wp_get_scheduled_event($hook);
            if (!$event) {
                foreach ((array) _get_cron_array() as $hooks) {
                    if (isset($hooks[$hook])) {
                        $first = reset($hooks[$hook]);
                        $event = (object) ['args' => $first['args'] ?? []];
                        break;
                    }
                }
            }
            if (!$event) {
                return new WP_Error('not_found', 'No scheduled task with that hook. See cron_list.', ['status' => 404]);
            }
            $started = microtime(true);
            do_action_ref_array($hook, (array) $event->args); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- runs the site's own scheduled hook
            ChangeSet::touch('cron', $hook);
            return ['ran' => $hook, 'seconds' => round(microtime(true) - $started, 2)];
        },
    ],

    'rewrite-flush' => [
        'label' => 'Refresh permalinks',
        'description' => 'Rebuilds WordPress\'s address rules: the fix for pages that show "not found" after adding a post type or changing permalinks.',
        'scope' => 'site:manage',
        'idempotent' => true,
        'capability' => 'manage_options',
        'execute' => static function (array $in): array {
            flush_rewrite_rules(false);
            return ['flushed' => true];
        },
    ],

    'transients-cleanup' => [
        'label' => 'Remove expired transients',
        'description' => 'Deletes expired temporary data (transients) from the database.',
        'scope' => 'site:manage',
        'idempotent' => true,
        'capability' => 'manage_options',
        'execute' => static function (array $in): array {
            global $wpdb;
            $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_timeout\\_%' AND option_value < UNIX_TIMESTAMP()");
            delete_expired_transients(true);
            return ['removed' => $before];
        },
    ],

    'maintenance-mode' => [
        'label' => 'Maintenance mode',
        'description' => 'Shows visitors a "back soon" page (HTTP 503, so search engines wait) while people who can edit still see the site. Pass enabled false to turn it off.',
        'scope' => 'site:manage',
        'destructive' => true,
        'capability' => 'manage_options',
        'input' => [
            'enabled' => ['type' => 'boolean'],
            'message' => ['type' => 'string', 'description' => 'What visitors read.'],
            'until' => ['type' => 'string', 'description' => 'When it should end, ISO 8601 (it turns itself off then).'],
        ],
        'required' => ['enabled'],
        'execute' => static function (array $in): array|WP_Error {
            $before = Maintenance::state();
            $until = null;
            if (!empty($in['until'])) {
                $until = strtotime((string) $in['until']);
                if ($until === false || $until <= time()) {
                    return new WP_Error('invalid_date', 'until must be a future ISO 8601 date.', ['status' => 400]);
                }
            }
            Maintenance::set((bool) $in['enabled'], (string) ($in['message'] ?? ''), $until);
            ChangeSet::record('option', Maintenance::OPTION, ['exists' => true, 'value' => $before], ['exists' => true, 'value' => Maintenance::state()], $in['enabled'] ? 'Maintenance mode on' : 'Maintenance mode off');
            return Maintenance::state();
        },
    ],
];
