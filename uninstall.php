<?php

/**
 * Deleting the plugin removes its data only when the settings say so (Concierge → Settings
 * → "Delete all data when the plugin is deleted"): the audit log may be needed later.
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

$concierge_settings = get_option('concierge_settings', []);
if (empty($concierge_settings['delete_data'])) {
    return;
}

define('CONCIERGE_DIR', __DIR__ . '/');
define('CONCIERGE_OPTION', 'concierge_settings');
require_once __DIR__ . '/includes/Install/Installer.php';
Concierge\Install\Installer::uninstall();
