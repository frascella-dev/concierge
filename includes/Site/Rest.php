<?php

/**
 * Calls WordPress's own REST endpoints from inside the request, as the current user.
 *
 * For templates, global styles, navigation and widgets the core endpoints already know the
 * rules (theme vs custom templates, theme.json validation, widget types): Concierge uses them
 * rather than repeating that logic.
 */

declare(strict_types=1);

namespace Concierge\Site;

use WP_Error;

final class Rest
{
    /**
     * @param array<string,mixed> $params
     * @return array<mixed>|WP_Error
     */
    public static function call(string $method, string $route, array $params = []): array|WP_Error
    {
        $request = new \WP_REST_Request($method, $route);
        if ($method === 'GET') {
            $request->set_query_params($params);
        } else {
            $request->set_body_params($params);
            $request->set_header('content-type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }
        $response = rest_do_request($request);
        $server = rest_get_server();
        $data = $server->response_to_data($response, false);
        if ($response->is_error()) {
            $error = $response->as_error();
            return new WP_Error((string) $error->get_error_code(), $error->get_error_message(), ['status' => $response->get_status()]);
        }
        return is_array($data) ? $data : [];
    }
}
