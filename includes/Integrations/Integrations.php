<?php

/**
 * What integrations add outside their tool modules: sections of content_get (SEO, ACF,
 * translations) and undo for their objects. Booted on every request; each part checks that
 * its plugin is active when it runs, since plugins load after Concierge.
 */

declare(strict_types=1);

namespace Concierge\Integrations;

use Concierge\Content\Languages;
use WP_Post;

final class Integrations
{
    public static function boot(): void
    {
        add_filter('concierge_post_full', [self::class, 'post_full'], 10, 3);
        foreach ([WooCommerce::class, Seo::class, Elementor::class, Acf::class] as $integration) {
            if (class_exists($integration) && method_exists($integration, 'boot')) {
                $integration::boot();
            }
        }
    }

    /**
     * @param array<string,mixed> $out
     * @param list<string> $include
     * @return array<string,mixed>
     */
    public static function post_full(array $out, WP_Post $post, array $include): array
    {
        if (in_array('seo', $include, true) && class_exists(Seo::class) && Seo::provider() !== null) {
            $out['seo'] = Seo::get('post', $post->ID);
        }
        if (in_array('acf', $include, true) && Acf::available()) {
            $out['acf'] = Acf::values((string) $post->ID);
        }
        if (in_array('translations', $include, true) && Languages::provider() !== null) {
            $out['language'] = Languages::of_post($post->ID);
            $out['translations'] = Languages::translations($post->ID);
        }
        return $out;
    }
}
