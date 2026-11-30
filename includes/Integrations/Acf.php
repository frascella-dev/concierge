<?php

/**
 * Advanced Custom Fields: which fields an object has, their values, and validated writes.
 *
 * Objects are named the way ACF names them: "42" (a post), "term_5", "user_3", "options"
 * (or an options page's post id). Values are read and written raw (ids for images and
 * relations, rows of sub-field keys for repeaters), so what is read can be written back.
 */

declare(strict_types=1);

namespace Concierge\Integrations;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Handlers;
use WP_Error;

final class Acf
{
    public static function boot(): void
    {
        Handlers::extend('acf', static fn (string $id): ?array => self::available() ? self::snapshot($id) : null, [self::class, 'restore']);
    }

    public static function available(): bool
    {
        return function_exists('acf_get_field_groups') && function_exists('update_field');
    }

    /**
     * The ACF id of an object, checking that it exists and the user may edit (or read) it.
     *
     * @param array<string,mixed> $in post_id | term_id | user_id | options_page
     */
    public static function object_id(array $in, bool $write): string|WP_Error
    {
        if (!empty($in['post_id'])) {
            $post = get_post((int) $in['post_id']);
            if (!$post) {
                return new WP_Error('not_found', 'No post with that id.', ['status' => 404]);
            }
            $cap = $write ? 'edit_post' : 'read_post';
            return current_user_can($cap, $post->ID) ? (string) $post->ID : new WP_Error('forbidden', 'Your account cannot edit this item.', ['status' => 403]);
        }
        if (!empty($in['term_id'])) {
            $term = get_term((int) $in['term_id']);
            if (!$term instanceof \WP_Term) {
                return new WP_Error('not_found', 'No term with that id.', ['status' => 404]);
            }
            return !$write || current_user_can('edit_term', $term->term_id) ? 'term_' . $term->term_id : new WP_Error('forbidden', 'Your account cannot edit this term.', ['status' => 403]);
        }
        if (!empty($in['user_id'])) {
            $user = get_userdata((int) $in['user_id']);
            if (!$user) {
                return new WP_Error('not_found', 'No user with that id.', ['status' => 404]);
            }
            return current_user_can('edit_user', $user->ID) ? 'user_' . $user->ID : new WP_Error('forbidden', 'Your account cannot edit this user.', ['status' => 403]);
        }
        if (!empty($in['options_page'])) {
            if (!current_user_can('manage_options')) {
                return new WP_Error('forbidden', 'Options pages need an administrator.', ['status' => 403]);
            }
            $page = (string) $in['options_page'];
            if ($page !== 'options' && function_exists('acf_get_options_page')) {
                $found = acf_get_options_page($page);
                if (is_array($found)) {
                    return (string) $found['post_id'];
                }
                return new WP_Error('not_found', sprintf('No options page "%s".', $page), ['status' => 404]);
            }
            return 'options';
        }
        return new WP_Error('invalid_arguments', 'Say which object: post_id, term_id, user_id or options_page.', ['status' => 400]);
    }

    /**
     * The field groups that apply to an object.
     *
     * @return list<array<string,mixed>>
     */
    public static function groups_for(string $acf_id): array
    {
        $filter = [];
        $decoded = acf_decode_post_id($acf_id);
        if ($decoded['type'] === 'post') {
            $filter = ['post_id' => (int) $decoded['id'], 'post_type' => get_post_type((int) $decoded['id'])];
        } elseif ($decoded['type'] === 'term') {
            $term = get_term((int) $decoded['id']);
            $filter = ['taxonomy' => $term instanceof \WP_Term ? $term->taxonomy : ''];
        } elseif ($decoded['type'] === 'user') {
            $filter = ['user_id' => (int) $decoded['id'], 'user_form' => 'edit'];
        } elseif ($decoded['type'] === 'option') {
            $filter = ['options_page' => self::options_slug($acf_id)];
        }
        return array_values(acf_get_field_groups($filter));
    }

    private static function options_slug(string $acf_id): string
    {
        if (function_exists('acf_get_options_pages')) {
            foreach ((array) acf_get_options_pages() as $page) {
                if (($page['post_id'] ?? '') === $acf_id) {
                    return (string) $page['menu_slug'];
                }
            }
        }
        return $acf_id;
    }

    /**
     * Every top-level field of an object, by name.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function fields_for(string $acf_id): array
    {
        $out = [];
        foreach (self::groups_for($acf_id) as $group) {
            foreach (acf_get_fields($group) ?: [] as $field) {
                if (($field['name'] ?? '') !== '') {
                    $out[$field['name']] = $field;
                }
            }
        }
        return $out;
    }

    /**
     * A field as an AI needs it to write a valid value.
     *
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    public static function describe(array $field): array
    {
        $out = [
            'name' => $field['name'],
            'key' => $field['key'],
            'label' => $field['label'],
            'type' => $field['type'],
        ];
        foreach (['instructions', 'required', 'default_value', 'placeholder', 'min', 'max', 'step', 'maxlength', 'multiple', 'allow_null', 'return_format', 'post_type', 'taxonomy', 'mime_types', 'display_format'] as $key) {
            if (isset($field[$key]) && $field[$key] !== '' && $field[$key] !== [] && $field[$key] !== 0) {
                $out[$key] = $field[$key];
            }
        }
        if (!empty($field['choices'])) {
            $out['choices'] = $field['choices'];
        }
        if (!empty($field['sub_fields'])) {
            $out['sub_fields'] = array_map([self::class, 'describe'], $field['sub_fields']);
        }
        if (!empty($field['layouts'])) {
            $out['layouts'] = array_values(array_map(static fn ($l) => [
                'name' => $l['name'],
                'label' => $l['label'],
                'sub_fields' => array_map([self::class, 'describe'], $l['sub_fields'] ?? []),
            ], $field['layouts']));
        }
        $out['value_format'] = self::value_format((string) $field['type']);
        return $out;
    }

    private static function value_format(string $type): string
    {
        return match ($type) {
            'image', 'file' => 'attachment id',
            'gallery' => 'list of attachment ids',
            'post_object', 'page_link', 'relationship' => 'post id, or a list of post ids when multiple',
            'taxonomy' => 'term id or list of term ids',
            'user' => 'user id or list of user ids',
            'true_false' => 'true or false',
            'checkbox' => 'list of choice keys',
            'select', 'radio', 'button_group' => 'a choice key (a list when multiple)',
            'date_picker' => 'YYYYMMDD',
            'date_time_picker' => 'YYYY-MM-DD HH:MM:SS',
            'time_picker' => 'HH:MM:SS',
            'repeater' => 'list of rows, each an object of sub-field names to values',
            'group' => 'object of sub-field names to values',
            'flexible_content' => 'list of rows, each with acf_fc_layout (the layout name) and its sub-field values',
            'link' => 'object with url, title, target',
            'google_map' => 'object with address, lat, lng',
            default => 'text',
        };
    }

    /**
     * The values of an object's fields, raw (what acf_fields_update accepts back).
     *
     * @return array<string,array<string,mixed>>
     */
    public static function values(string $acf_id): array
    {
        $out = [];
        foreach (self::fields_for($acf_id) as $name => $field) {
            $value = get_field($field['key'], $acf_id, false);
            $out[$name] = ['type' => $field['type'], 'label' => $field['label'], 'value' => self::named($value, $field)];
        }
        return $out;
    }

    /**
     * Repeater, group and flexible rows come back keyed by field key: name them.
     *
     * @param array<string,mixed> $field
     */
    private static function named(mixed $value, array $field): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $subs = [];
        foreach ($field['sub_fields'] ?? [] as $sub) {
            $subs[$sub['key']] = $sub;
        }
        foreach ($field['layouts'] ?? [] as $layout) {
            foreach ($layout['sub_fields'] ?? [] as $sub) {
                $subs[$sub['key']] = $sub;
            }
        }
        if ($subs === []) {
            return $value;
        }
        $rename = static function (array $row) use ($subs): array {
            $out = [];
            foreach ($row as $key => $v) {
                $sub = $subs[$key] ?? null;
                $out[$sub ? $sub['name'] : $key] = $sub ? self::named($v, $sub) : $v;
            }
            return $out;
        };
        if ($field['type'] === 'group') {
            return $rename($value);
        }
        return array_values(array_map(static fn ($row) => is_array($row) ? $rename($row) : $row, $value));
    }

    /** @return array<string,mixed> keyed by field key: the raw stored values, for undo */
    public static function snapshot(string $acf_id): array
    {
        $out = [];
        foreach (self::fields_for($acf_id) as $field) {
            $out[$field['key']] = get_field($field['key'], $acf_id, false);
        }
        ksort($out);
        return $out;
    }

    public static function restore(string $acf_id, mixed $before): bool|WP_Error
    {
        if (!self::available() || !is_array($before)) {
            return new WP_Error('not_revertable', 'ACF is not active.');
        }
        $decoded = acf_decode_post_id($acf_id);
        $allowed = match ($decoded['type']) {
            'post' => current_user_can('edit_post', (int) $decoded['id']),
            'term' => current_user_can('edit_term', (int) $decoded['id']),
            'user' => current_user_can('edit_user', (int) $decoded['id']),
            default => current_user_can('manage_options'),
        };
        if (!$allowed) {
            return new WP_Error('forbidden', 'Your account cannot edit these fields.');
        }
        foreach ($before as $key => $value) {
            if ($value === null) {
                delete_field((string) $key, $acf_id);
            } else {
                update_field((string) $key, $value, $acf_id);
            }
        }
        return true;
    }

    /**
     * Validates and saves values given by field name (or key).
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>|WP_Error
     */
    public static function update(string $acf_id, array $values): array|WP_Error
    {
        $fields = self::fields_for($acf_id);
        $by_key = array_column($fields, null, 'key');
        $errors = [];
        $resolved = [];
        acf_reset_validation_errors();
        foreach ($values as $selector => $value) {
            $field = $fields[$selector] ?? $by_key[$selector] ?? null;
            if ($field === null) {
                $errors[] = sprintf('"%s" is not a field of this object. Its fields: %s.', $selector, implode(', ', array_keys($fields)) ?: 'none');
                continue;
            }
            $value = self::keyed($value, $field);
            $choice_error = self::check_choices($value, $field);
            if ($choice_error !== null) {
                $errors[] = $choice_error;
                continue;
            }
            acf_validate_value($value, $field, 'acf[' . $field['key'] . ']');
            $resolved[$field['key']] = [$field, $value];
        }
        foreach (acf_get_validation_errors() ?: [] as $error) {
            $errors[] = wp_strip_all_tags((string) ($error['message'] ?? ''));
        }
        if ($errors !== []) {
            return new WP_Error('invalid_value', implode(' ', $errors), ['status' => 400]);
        }
        $before = self::snapshot($acf_id);
        foreach ($resolved as $key => [, $value]) {
            update_field($key, $value, $acf_id);
        }
        ChangeSet::record('acf', $acf_id, $before, self::snapshot($acf_id), sprintf('Custom fields of %s: %s', $acf_id, implode(', ', array_map(static fn ($r) => $r[0]['name'], $resolved))));
        return ['object' => $acf_id, 'updated' => array_values(array_map(static fn ($r) => $r[0]['name'], $resolved)), 'fields' => self::values($acf_id)];
    }

    /**
     * Rows given with sub-field names become rows keyed by sub-field key, as ACF stores them.
     *
     * @param array<string,mixed> $field
     */
    private static function keyed(mixed $value, array $field): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $subs = [];
        foreach ($field['sub_fields'] ?? [] as $sub) {
            $subs[$sub['name']] = $sub;
        }
        $layouts = [];
        foreach ($field['layouts'] ?? [] as $layout) {
            foreach ($layout['sub_fields'] ?? [] as $sub) {
                $layouts[$layout['name']][$sub['name']] = $sub;
            }
        }
        $rekey = static function (array $row, array $subs): array {
            $out = [];
            foreach ($row as $name => $v) {
                $sub = $subs[$name] ?? null;
                $out[$sub ? $sub['key'] : $name] = $sub ? self::keyed($v, $sub) : $v;
            }
            return $out;
        };
        return match ($field['type']) {
            'group' => $rekey($value, $subs),
            'repeater' => array_values(array_map(static fn ($row) => is_array($row) ? $rekey($row, $subs) : $row, $value)),
            'flexible_content' => array_values(array_map(static fn ($row) => is_array($row) ? $rekey($row, $layouts[$row['acf_fc_layout'] ?? ''] ?? []) : $row, $value)),
            default => $value,
        };
    }

    /** @param array<string,mixed> $field */
    private static function check_choices(mixed $value, array $field): ?string
    {
        if (empty($field['choices']) || !in_array($field['type'], ['select', 'radio', 'checkbox', 'button_group'], true) || $value === null || $value === '') {
            return null;
        }
        $allowed = array_map('strval', array_keys($field['choices']));
        foreach ((array) $value as $v) {
            if (!in_array((string) $v, $allowed, true) && empty($field['allow_custom'])) {
                return sprintf('"%s" is not a choice of %s (%s).', is_scalar($v) ? (string) $v : 'value', $field['name'], implode(', ', $allowed));
            }
        }
        return null;
    }
}
