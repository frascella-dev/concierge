<?php

/**
 * Users: list, create, edit, delete. Passwords are never read or set by an AI: new users
 * get a link to choose their own.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;

$user_out = static function (WP_User $u, bool $full = false): array {
    $out = [
        'id' => $u->ID,
        'username' => $u->user_login,
        'name' => $u->display_name,
        'email' => $u->user_email,
        'roles' => array_values($u->roles),
        'registered' => mysql_to_rfc3339($u->user_registered),
    ];
    if ($full) {
        $out += [
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'nickname' => $u->nickname,
            'url' => $u->user_url,
            'description' => $u->description,
            'posts' => (int) count_user_posts($u->ID, 'post', true),
            'pages' => (int) count_user_posts($u->ID, 'page', true),
        ];
    }
    return $out;
};

$role_allowed = static function (string $role): bool|WP_Error {
    if (!function_exists('get_editable_roles')) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
    }
    if (!array_key_exists($role, get_editable_roles())) {
        return new WP_Error('invalid_role', sprintf('Role "%s" does not exist or your account cannot give it. Roles you can give: %s.', $role, implode(', ', array_keys(get_editable_roles()))), ['status' => 400]);
    }
    return true;
};

return [
    'users-list' => [
        'label' => 'List users',
        'description' => 'The site\'s users: id, username, name, email, roles. Filter by role or search.',
        'readonly' => true,
        'scope' => 'users:manage',
        'capability' => 'list_users',
        'input' => [
            'role' => ['type' => 'string'],
            'search' => ['type' => 'string'],
        ] + Schema::paging(20, 100),
        'execute' => static function (array $in) use ($user_out): array {
            $args = ['number' => $in['per_page'], 'paged' => $in['page'], 'orderby' => 'registered', 'order' => 'DESC', 'count_total' => true];
            if (!empty($in['role'])) {
                $args['role'] = $in['role'];
            }
            if (!empty($in['search'])) {
                $args['search'] = '*' . $in['search'] . '*';
            }
            $query = new WP_User_Query($args);
            return ['items' => array_map($user_out, $query->get_results()), 'total' => $query->get_total()];
        },
    ],

    'user-get' => [
        'label' => 'User details',
        'description' => 'One user: names, email, roles, website, bio, how much they published.',
        'readonly' => true,
        'scope' => 'users:manage',
        'capability' => 'list_users',
        'input' => ['id' => Schema::id('user')],
        'required' => ['id'],
        'execute' => static function (array $in) use ($user_out): array|WP_Error {
            $user = get_userdata((int) $in['id']);
            return $user ? $user_out($user, true) : new WP_Error('not_found', 'No user with that id.', ['status' => 404]);
        },
    ],

    'user-create' => [
        'label' => 'Create a user',
        'description' => 'Adds a user with a role. They receive an email with a link to set their password (send_invite: false skips it). The password is never shown.',
        'scope' => 'users:manage',
        'capability' => 'create_users',
        'input' => [
            'username' => ['type' => 'string', 'minLength' => 1],
            'email' => ['type' => 'string', 'format' => 'email'],
            'role' => ['type' => 'string', 'default' => 'subscriber'],
            'first_name' => ['type' => 'string'],
            'last_name' => ['type' => 'string'],
            'display_name' => ['type' => 'string'],
            'send_invite' => ['type' => 'boolean', 'default' => true],
        ],
        'required' => ['username', 'email'],
        'execute' => static function (array $in) use ($user_out, $role_allowed): array|WP_Error {
            $allowed = $role_allowed((string) $in['role']);
            if (is_wp_error($allowed)) {
                return $allowed;
            }
            $id = wp_insert_user(wp_slash(array_filter([
                'user_login' => sanitize_user((string) $in['username'], true),
                'user_email' => sanitize_email((string) $in['email']),
                'user_pass' => wp_generate_password(32, true, true),
                'role' => $in['role'],
                'first_name' => $in['first_name'] ?? null,
                'last_name' => $in['last_name'] ?? null,
                'display_name' => $in['display_name'] ?? null,
            ], static fn ($v) => $v !== null)));
            if (is_wp_error($id)) {
                return $id;
            }
            if ($in['send_invite']) {
                wp_send_new_user_notifications($id, 'user');
            }
            ChangeSet::record('user', $id, null, Snapshot::user($id), 'Created user ' . $in['username']);
            return $user_out(get_userdata($id), true) + ['invited' => (bool) $in['send_invite']];
        },
    ],

    'user-update' => [
        'label' => 'Update a user',
        'description' => 'Changes a user\'s names, email, website, bio or role. Passwords cannot be changed here.',
        'scope' => 'users:manage',
        'idempotent' => true,
        'capability' => static fn (array $in): bool => empty($in['id']) ? current_user_can('edit_users') : current_user_can('edit_user', (int) $in['id']),
        'input' => [
            'id' => Schema::id('user'),
            'email' => ['type' => 'string', 'format' => 'email'],
            'display_name' => ['type' => 'string'],
            'first_name' => ['type' => 'string'],
            'last_name' => ['type' => 'string'],
            'nickname' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'role' => ['type' => 'string'],
        ],
        'required' => ['id'],
        'execute' => static function (array $in) use ($user_out, $role_allowed): array|WP_Error {
            $user = get_userdata((int) $in['id']);
            if (!$user) {
                return new WP_Error('not_found', 'No user with that id.', ['status' => 404]);
            }
            $before = Snapshot::user($user->ID);
            $data = ['ID' => $user->ID];
            foreach (['email' => 'user_email', 'display_name' => 'display_name', 'first_name' => 'first_name', 'last_name' => 'last_name', 'nickname' => 'nickname', 'url' => 'user_url', 'description' => 'description'] as $key => $field) {
                if (isset($in[$key])) {
                    $data[$field] = $in[$key];
                }
            }
            if (isset($in['role'])) {
                if ($user->ID === get_current_user_id()) {
                    return new WP_Error('forbidden', 'You cannot change your own role.', ['status' => 403]);
                }
                if (!current_user_can('promote_user', $user->ID)) {
                    return new WP_Error('forbidden', 'Your account cannot change this user\'s role.', ['status' => 403]);
                }
                $allowed = $role_allowed((string) $in['role']);
                if (is_wp_error($allowed)) {
                    return $allowed;
                }
                $data['role'] = $in['role'];
            }
            $updated = wp_update_user(wp_slash($data));
            if (is_wp_error($updated)) {
                return $updated;
            }
            ChangeSet::record('user', $user->ID, $before, Snapshot::user($user->ID), 'Updated user ' . $user->user_login);
            return $user_out(get_userdata($user->ID), true);
        },
    ],

    'user-delete' => [
        'label' => 'Delete a user',
        'description' => 'Deletes a user permanently. Their content goes to the user in reassign (required, so nothing is lost).',
        'scope' => 'users:manage',
        'destructive' => true,
        'capability' => static fn (array $in): bool => empty($in['id']) ? current_user_can('delete_users') : current_user_can('delete_user', (int) $in['id']),
        'input' => [
            'id' => Schema::id('user'),
            'reassign' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Who receives their content.'],
        ],
        'required' => ['id', 'reassign'],
        'execute' => static function (array $in): array|WP_Error {
            $id = (int) $in['id'];
            if ($id === get_current_user_id()) {
                return new WP_Error('forbidden', 'You cannot delete your own account here.', ['status' => 403]);
            }
            $user = get_userdata($id);
            if (!$user || !get_userdata((int) $in['reassign']) || $id === (int) $in['reassign']) {
                return new WP_Error('not_found', 'Check id and reassign: both must be existing, different users.', ['status' => 400]);
            }
            require_once ABSPATH . 'wp-admin/includes/user.php';
            if (!wp_delete_user($id, (int) $in['reassign'])) {
                return new WP_Error('delete_failed', 'WordPress could not delete the user.');
            }
            ChangeSet::touch('user', $id);
            return ['deleted' => true, 'id' => $id, 'username' => $user->user_login, 'content_to' => (int) $in['reassign']];
        },
    ],
];
