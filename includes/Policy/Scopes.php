<?php

/**
 * OAuth scopes: what a connection may do, on top of what its WordPress user may do.
 *
 * Scopes never grant anything a user's capabilities do not: an Editor who approves
 * `extensions:manage` still cannot install plugins. They only narrow.
 */

declare(strict_types=1);

namespace Concierge\Policy;

final class Scopes
{
    /** @return array<string,array{label:string,description:string,sensitive:bool}> */
    public static function all(): array
    {
        $scopes = [
            'content:read' => [__('Read content', 'concierge'), __('Posts, pages, media, categories, comments, menus and site details.', 'concierge'), false],
            'content:write' => [__('Write content', 'concierge'), __('Create and edit posts, pages, blocks, categories and menus.', 'concierge'), false],
            'media:write' => [__('Manage media', 'concierge'), __('Upload, edit and delete files in the media library.', 'concierge'), false],
            'comments:moderate' => [__('Moderate comments', 'concierge'), __('Reply to, approve, spam and delete comments.', 'concierge'), false],
            'users:manage' => [__('Manage users', 'concierge'), __('See users and their email addresses, create and edit users.', 'concierge'), true],
            'site:manage' => [__('Manage the site', 'concierge'), __('Settings, appearance, templates, caches and maintenance.', 'concierge'), true],
            'extensions:manage' => [__('Manage plugins and themes', 'concierge'), __('Install, activate, update and delete plugins and themes.', 'concierge'), true],
            'woocommerce:read' => [__('Read the shop', 'concierge'), __('Products, orders and reports.', 'concierge'), false],
            'woocommerce:write' => [__('Manage the shop', 'concierge'), __('Edit products, stock, coupons and orders; refunds.', 'concierge'), true],
            'woocommerce:customers' => [__('Shop customers', 'concierge'), __('Customer names, addresses and order history (personal data).', 'concierge'), true],
            'abilities:run' => [__('Other plugins\' abilities', 'concierge'), __('Run the abilities other plugins publish, where you enabled them.', 'concierge'), true],
            'developer' => [__('Developer tools', 'concierge'), __('Files, database queries, debug log, WP-CLI. Administrators only.', 'concierge'), true],
        ];
        $out = [];
        foreach ($scopes as $id => [$label, $description, $sensitive]) {
            $out[$id] = compact('label', 'description', 'sensitive');
        }
        /** The scopes Concierge knows. */
        return apply_filters('concierge_scopes', $out);
    }

    /** A write scope includes its read scope. */
    private const IMPLIES = [
        'content:write' => ['content:read'],
        'woocommerce:write' => ['woocommerce:read'],
        'woocommerce:customers' => ['woocommerce:read'],
    ];

    /** @param list<string> $granted */
    public static function satisfies(array $granted, string $needed): bool
    {
        if (in_array($needed, $granted, true)) {
            return true;
        }
        foreach ($granted as $scope) {
            if (in_array($needed, self::IMPLIES[$scope] ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Parses a space-separated scope string, keeping only known scopes.
     *
     * @return list<string>
     */
    public static function parse(string $scope): array
    {
        $known = array_keys(self::all());
        $asked = array_filter(preg_split('/\s+/', trim($scope)) ?: []);
        return array_values(array_unique(array_intersect($asked, $known)));
    }

    /**
     * Presets offered on the consent screen and for personal tokens.
     *
     * @return array<string,array{label:string,description:string,scopes:list<string>}>
     */
    public static function presets(): array
    {
        return [
            'read' => [
                'label' => __('Read only', 'concierge'),
                'description' => __('Can look at everything you can, change nothing.', 'concierge'),
                'scopes' => ['content:read', 'woocommerce:read'],
            ],
            'writer' => [
                'label' => __('Writer', 'concierge'),
                'description' => __('Writes and edits content and media, moderates comments.', 'concierge'),
                'scopes' => ['content:read', 'content:write', 'media:write', 'comments:moderate'],
            ],
            'manager' => [
                'label' => __('Site manager', 'concierge'),
                'description' => __('Everything a writer does, plus settings, appearance and the shop.', 'concierge'),
                'scopes' => ['content:read', 'content:write', 'media:write', 'comments:moderate', 'site:manage', 'woocommerce:read', 'woocommerce:write'],
            ],
            'admin' => [
                'label' => __('Administrator', 'concierge'),
                'description' => __('Everything your account can do, except developer tools.', 'concierge'),
                'scopes' => array_values(array_diff(array_keys(self::all()), ['developer'])),
            ],
        ];
    }
}
