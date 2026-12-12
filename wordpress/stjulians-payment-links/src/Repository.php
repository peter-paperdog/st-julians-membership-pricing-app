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

    /**
     * Requests for the same thing: the same type and reference, or, when there is no reference, the same
     * type and member name (ignoring case and spacing) among requests without a reference.
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private static function sameMember(string $type, string $reference, string $name): array
    {
        if ($reference !== '') {
            return ['request_type = %s AND member_reference = %s', [$type, $reference]];
        }
        return ["request_type = %s AND member_reference = '' AND LOWER(member_name) = %s", [$type, self::nameKey($name)]];
    }

    /** A member name as stored for matching: single spaces, lower case. */
    public static function nameKey(string $name): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }

    /** @return PaymentRequest[] */
    public function findOpenFor(string $type, string $reference, string $name = ''): array
    {
        global $wpdb;
        [$where, $args] = self::sameMember($type, $reference, $name);
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE {$where} AND status IN ('creating','active','failed') ORDER BY id",
            $args
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    /** @return PaymentRequest[] */
    public function findRecentlyPaidFor(string $type, string $reference, string $name = '', int $days = 365): array
    {
        global $wpdb;
        [$where, $args] = self::sameMember($type, $reference, $name);
        $args[] = self::now(-$days * DAY_IN_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE {$where} AND status = 'paid' AND paid_at >= %s ORDER BY id DESC",
            $args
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
            $where[] = '(member_name LIKE %s OR member_reference LIKE %s OR public_id LIKE %s OR email LIKE %s)';
            array_push($args, $like, $like, $like, $like);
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

    /** @return PaymentRequest[] Active requests whose expiry time has passed, oldest first. */
    public function findExpired(int $limit = 50): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY expires_at LIMIT %d",
            self::now(),
            $limit
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    /**
     * Active requests whose reminder is due and not sent yet.
     *
     * @return PaymentRequest[]
     */
    public function findDueReminders(int $limit = 50): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE status = 'active' AND remind_at IS NOT NULL AND remind_at <= %s AND reminded_at IS NULL AND email IS NOT NULL ORDER BY remind_at LIMIT %d",
            self::now(),
            $limit
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    /** Marks the reminder as sent before sending, so two cron runs cannot both send it. */
    public function claimReminder(int $id): bool
    {
        global $wpdb;
        $now = self::now();
        return (int) $wpdb->query($wpdb->prepare(
            'UPDATE ' . Schema::requestsTable() . " SET reminded_at = %s, updated_at = %s WHERE id = %d AND status = 'active' AND reminded_at IS NULL",
            $now,
            $now,
            $id
        )) === 1;
    }

    /**
     * Requests paid in [$fromUtc, $toUtc) in the given provider mode, oldest first.
     *
     * @return object[] Request rows.
     */
    public function paidBetween(string $fromUtc, string $toUtc, string $mode): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE status = 'paid' AND paid_at >= %s AND paid_at < %s AND provider_mode = %s ORDER BY paid_at, id",
            $fromUtc,
            $toUtc,
            $mode
        )) ?: [];
    }

    /**
     * Refunds that succeeded or are on their way, recorded in [$fromUtc, $toUtc), with their request's fields.
     *
     * @return object[] Refund rows plus public_id, request_type, member_reference, member_name, currency, provider_payment_ref.
     */
    public function refundsBetween(string $fromUtc, string $toUtc, string $mode): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT f.*, r.public_id, r.request_type, r.member_reference, r.member_name, r.currency, r.provider_payment_ref FROM ' . Schema::refundsTable() . ' f'
            . ' JOIN ' . Schema::requestsTable() . " r ON r.id = f.request_id WHERE f.status IN ('succeeded','pending') AND f.created_at >= %s AND f.created_at < %s AND r.provider_mode = %s ORDER BY f.created_at, f.id",
            $fromUtc,
            $toUtc,
            $mode
        )) ?: [];
    }

    /**
     * Active (unpaid) requests right now, per type.
     *
     * @return array<string, array{count: int, pence: int}>
     */
    public function outstanding(string $mode): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT request_type, COUNT(*) AS n, SUM(amount_pence) AS pence FROM ' . Schema::requestsTable() . " WHERE status = 'active' AND provider_mode = %s GROUP BY request_type",
            $mode
        )) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->request_type] = ['count' => (int) $row->n, 'pence' => (int) $row->pence];
        }
        return $out;
    }

    /**
     * Requests that are stuck: link creation failed or unconfirmed, or an active link past its expiry.
     *
     * @return PaymentRequest[]
     */
    public function findStuck(string $mode, int $limit = 20): array
    {
        global $wpdb;
        $now = self::now();
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE provider_mode = %s AND (status = 'failed'"
            . " OR (status = 'creating' AND (locked_until IS NULL OR locked_until <= %s))"
            . " OR (status = 'active' AND expires_at IS NOT NULL AND expires_at <= %s)) ORDER BY updated_at DESC LIMIT %d",
            $mode,
            $now,
            $now,
            $limit
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    /**
     * The latest of each given event per request since $sinceUtc.
     *
     * @param string[] $events
     * @return object[] request_id, event, created_at
     */
    public function recentEvents(array $events, string $sinceUtc, string $mode, int $limit = 20): array
    {
        global $wpdb;
        $in = implode(',', array_fill(0, count($events), '%s'));
        return $wpdb->get_results($wpdb->prepare(
            'SELECT e.request_id, e.event, MAX(e.created_at) AS created_at FROM ' . Schema::eventsTable() . ' e JOIN ' . Schema::requestsTable()
            . " r ON r.id = e.request_id WHERE e.event IN ({$in}) AND e.created_at >= %s AND r.provider_mode = %s"
            . ' GROUP BY e.request_id, e.event ORDER BY created_at DESC LIMIT %d',
            array_merge($events, [$sinceUtc, $mode, $limit])
        )) ?: [];
    }

    /**
     * Refunds still not confirmed by the provider a few minutes after they were started.
     *
     * @return object[] request_id, amount_pence, status, updated_at
     */
    public function stuckRefunds(string $mode, int $olderThanSeconds = 300): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT f.request_id, f.amount_pence, f.status, f.updated_at FROM ' . Schema::refundsTable() . ' f JOIN ' . Schema::requestsTable()
            . " r ON r.id = f.request_id WHERE f.status IN ('requested','unconfirmed') AND f.updated_at <= %s AND r.provider_mode = %s ORDER BY f.updated_at DESC LIMIT 20",
            self::now(-$olderThanSeconds),
            $mode
        )) ?: [];
    }

    /** @return PaymentRequest[] Active links that expire within $seconds, soonest first. */
    public function findExpiringSoon(string $mode, int $seconds, int $limit = 10): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE status = 'active' AND provider_mode = %s AND expires_at > %s AND expires_at <= %s ORDER BY expires_at LIMIT %d",
            $mode,
            self::now(),
            self::now($seconds),
            $limit
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    /** @return PaymentRequest[] The latest payments, newest first. */
    public function findRecentlyPaid(string $mode, int $limit = 5): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . " WHERE status = 'paid' AND provider_mode = %s ORDER BY paid_at DESC, id DESC LIMIT %d",
            $mode,
            $limit
        ));
        return array_map([PaymentRequest::class, 'fromRow'], $rows ?: []);
    }

    public function findByPaymentRef(string $provider, string $paymentRef): ?PaymentRequest
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Schema::requestsTable() . ' WHERE provider = %s AND provider_payment_ref = %s',
            $provider,
            $paymentRef
        ));
        return $row ? PaymentRequest::fromRow($row) : null;
    }

    /** @return object|null A row of the refunds table. */
    public function findRefundByKey(string $key): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::refundsTable() . ' WHERE idempotency_key = %s', $key)) ?: null;
    }

    /** @return object|null */
    public function findRefundByProviderId(string $providerRefundId): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::refundsTable() . ' WHERE provider_refund_id = %s', $providerRefundId)) ?: null;
    }

    /**
     * Returns null if the idempotency key (or provider refund id) already exists.
     *
     * @param array<string, mixed> $data
     */
    public function insertRefund(array $data): ?int
    {
        global $wpdb;
        $now = self::now();
        $data += ['created_at' => $now, 'updated_at' => $now];
        $suppress = $wpdb->suppress_errors(true);
        $ok = $wpdb->insert(Schema::refundsTable(), $data);
        $wpdb->suppress_errors($suppress);
        return $ok ? (int) $wpdb->insert_id : null;
    }

    /** @param array<string, mixed> $set */
    public function updateRefund(int $id, array $set): bool
    {
        global $wpdb;
        $set['updated_at'] = self::now();
        $suppress = $wpdb->suppress_errors(true);
        $ok = $wpdb->update(Schema::refundsTable(), $set, ['id' => $id]);
        $wpdb->suppress_errors($suppress);
        return $ok !== false;
    }

    /** @return array<int, array<string, mixed>> */
    public function refunds(int $requestId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . Schema::refundsTable() . ' WHERE request_id = %d ORDER BY id', $requestId));
        $out = [];
        foreach ($rows ?: [] as $row) {
            $user = $row->created_by ? get_userdata((int) $row->created_by) : null;
            $out[] = [
                'id' => (int) $row->id,
                'amount_pence' => (int) $row->amount_pence,
                'amount_formatted' => Money::format((int) $row->amount_pence),
                'reason' => $row->reason,
                'note' => $row->note,
                'status' => $row->status,
                'provider_refund_id' => $row->provider_refund_id,
                'created_by' => $user ? $user->display_name : null,
                'created_at' => gmdate('c', (int) strtotime($row->created_at . ' UTC')),
                'last_error' => $row->last_error,
            ];
        }
        return $out;
    }

    /** Pence refunded or being refunded: every refund row except failed ones. Guards against refunding too much. */
    public function reservedRefundPence(int $requestId): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(SUM(amount_pence), 0) FROM ' . Schema::refundsTable() . " WHERE request_id = %d AND status <> 'failed'",
            $requestId
        ));
    }

    /** Recomputes refunded_pence from the refunds the provider has accepted (so it is idempotent). */
    public function recomputeRefunded(int $requestId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Schema::requestsTable() . ' SET refunded_pence = (SELECT COALESCE(SUM(amount_pence), 0) FROM ' . Schema::refundsTable()
            . " WHERE request_id = %d AND status IN ('succeeded','pending')), updated_at = %s WHERE id = %d",
            $requestId,
            self::now(),
            $requestId
        ));
    }
}
