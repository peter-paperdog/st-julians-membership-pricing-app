<?php

namespace StJulians\PaymentLinks;

final class Repository
{
    public static function now(int $offsetSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
    }

    public function find(int $id): ?PaymentRequest
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::requestsTable() . ' WHERE id = %d', $id));
        return $row ? PaymentRequest::fromRow($row) : null;
    }

    public function findByIdempotencyKey(string $key): ?PaymentRequest
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::requestsTable() . ' WHERE idempotency_key = %s', $key));
        return $row ? PaymentRequest::fromRow($row) : null;
    }

    public function findByPayToken(string $token): ?PaymentRequest
    {
        global $wpdb;
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::requestsTable() . ' WHERE pay_token = %s', $token));
        return $row ? PaymentRequest::fromRow($row) : null;
    }

    public function findByProviderLinkId(string $provider, string $linkId): ?PaymentRequest
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . ' WHERE provider = %s AND provider_link_id = %s',
            $provider,
            $linkId
        ));
        return $row ? PaymentRequest::fromRow($row) : null;
    }

    /** @return PaymentRequest[] */
    public function findOpenFor(string $type, string $reference): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE request_type = %s AND member_reference = %s AND status IN ('creating','active','failed') ORDER BY id",
            $type,
            $reference
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    /** @return PaymentRequest[] */
    public function findRecentlyPaidFor(string $type, string $reference, int $days = 365): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE request_type = %s AND member_reference = %s AND status = 'paid' AND paid_at >= %s ORDER BY id DESC",
            $type,
            $reference,
            self::now(-$days * DAY_IN_SECONDS)
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    /**
     * @param array{status?: string, search?: string, limit?: int, offset?: int} $filters
     * @return array{items: PaymentRequest[], total: int}
     */
    public function search(array $filters): array
    {
        global $wpdb;
        $where = ['1=1'];
        $args = [];
        if (!empty($filters['status'])) {
            $where[] = 'status = %s';
            $args[] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $like = '%' . $wpdb->esc_like($filters['search']) . '%';
            $where[] = '(member_reference LIKE %s OR public_id LIKE %s OR email LIKE %s)';
            array_push($args, $like, $like, $like);
        }
        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 25)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $countSql = 'SELECT COUNT(*) FROM ' . Schema::requestsTable() . " WHERE {$whereSql}";
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare($countSql, $args) : $countSql);

        $sql = 'SELECT * FROM ' . Schema::requestsTable() . " WHERE {$whereSql} ORDER BY id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($args, [$limit, $offset])));
        return ['items' => array_map([PaymentRequest::class, 'fromRow'], $rows ?: []), 'total' => $total];
    }

    /**
     * Inserts a new request. Returns null if the idempotency key or public id already exists.
     *
     * @param array<string, mixed> $data
     */
    public function insert(array $data): ?int
    {
        global $wpdb;
        $now = self::now();
        $data += ['created_at' => $now, 'updated_at' => $now];
        $suppress = $wpdb->suppress_errors(true);
        $ok = $wpdb->insert(Schema::requestsTable(), $data);
        $wpdb->suppress_errors($suppress);
        return $ok ? (int) $wpdb->insert_id : null;
    }

    /**
     * Compare-and-set: updates the row only while it is in one of $fromStatuses.
     * Returns true if this call made the change.
     *
     * @param string[] $fromStatuses
     * @param array<string, mixed> $set
     */
    public function transition(int $id, array $fromStatuses, array $set): bool
    {
        global $wpdb;
        $set['updated_at'] = self::now();
        $assignments = [];
        $args = [];
        foreach ($set as $column => $value) {
            if ($value === null) {
                $assignments[] = "{$column} = NULL";
            } else {
                $assignments[] = "{$column} = " . (is_int($value) ? '%d' : '%s');
                $args[] = $value;
            }
        }
        $placeholders = implode(',', array_fill(0, count($fromStatuses), '%s'));
        $args[] = $id;
        $args = array_merge($args, $fromStatuses);
        $sql = 'UPDATE ' . Schema::requestsTable() . ' SET ' . implode(', ', $assignments) . " WHERE id = %d AND status IN ({$placeholders})";
        return (int) $wpdb->query($wpdb->prepare($sql, $args)) === 1;
    }

    /**
     * Takes the creation lock for a retry. Only one caller can win.
     * A definitively failed request starts a new attempt (fresh provider idempotency keys);
     * an unconfirmed one repeats the same attempt so the provider replays its earlier result.
     */
    public function claimRetry(int $id, int $lockSeconds): bool
    {
        global $wpdb;
        $now = self::now();
        $until = self::now($lockSeconds);
        $table = Schema::requestsTable();
        $failed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'creating', attempt = attempt + 1, locked_until = %s, last_error = NULL, updated_at = %s WHERE id = %d AND status = 'failed'",
            $until,
            $now,
            $id
        ));
        if ((int) $failed === 1) {
            return true;
        }
        $stale = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET locked_until = %s, updated_at = %s WHERE id = %d AND status = 'creating' AND (locked_until IS NULL OR locked_until <= %s)",
            $until,
            $now,
            $id,
            $now
        ));
        return (int) $stale === 1;
    }

    /**
     * Records an audit event. With a provider event id, returns false if that event was already recorded.
     *
     * @param array<string, mixed> $details
     */
    public function addEvent(?int $requestId, string $event, ?int $userId, array $details = [], ?string $providerEventId = null): bool
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $ok = $wpdb->insert(Schema::eventsTable(), [
            'request_id' => $requestId,
            'event' => $event,
            'user_id' => $userId,
            'provider_event_id' => $providerEventId,
            'details' => $details ? wp_json_encode($details) : null,
            'created_at' => self::now(),
        ]);
        $wpdb->suppress_errors($suppress);
        return (bool) $ok;
    }

    /**
     * Data minimisation: forgets member email addresses once a request is closed and old enough.
     * Returns the number of requests changed.
     */
    public function purgeEmails(int $days): int
    {
        global $wpdb;
        return (int) $wpdb->query($wpdb->prepare(
            'UPDATE ' . Schema::requestsTable() . " SET email = NULL WHERE email IS NOT NULL AND status IN ('paid','cancelled') AND updated_at < %s",
            self::now(-$days * DAY_IN_SECONDS)
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public function events(int $requestId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::eventsTable() . ' WHERE request_id = %d ORDER BY id',
            $requestId
        ));
        $out = [];
        foreach ($rows ?: [] as $row) {
            $user = $row->user_id ? get_userdata((int) $row->user_id) : null;
            $out[] = [
                'event' => $row->event,
                'user' => $user ? $user->display_name : null,
                'details' => $row->details ? json_decode($row->details, true) : null,
                'created_at' => gmdate('c', (int) strtotime($row->created_at . ' UTC')),
            ];
        }
        return $out;
    }
}
