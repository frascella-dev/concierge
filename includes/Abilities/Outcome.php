<?php

/**
 * What a tool call produced: the result or the error, and where it was logged.
 */

declare(strict_types=1);

namespace Concierge\Abilities;

final class Outcome
{
    /** @param list<int> $changes Ids of the recorded changes. */
    public function __construct(
        public readonly mixed $result,
        public readonly int $log_id,
        public readonly array $changes = [],
    ) {
    }

    public function ok(): bool
    {
        return !is_wp_error($this->result);
    }

    public function error(): ?\WP_Error
    {
        return is_wp_error($this->result) ? $this->result : null;
    }
}
