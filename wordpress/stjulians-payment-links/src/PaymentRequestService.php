<?php

namespace StJulians\PaymentLinks;

use StJulians\PaymentLinks\Provider\PaymentResult;
use StJulians\PaymentLinks\Provider\Provider;
use StJulians\PaymentLinks\Provider\ProviderException;
use StJulians\PaymentLinks\Provider\RefundResult;

/**
 * The staff workflow: validate → create one link per request → cancel / check / record payment.
 *
 * Guarantees:
 *  - the same submission (idempotency key) never creates a second request or link;
 *  - a request has at most one provider link, and at most one open request exists per
 *    type + reference (or type + member name when there is no reference) unless staff explicitly
 *    replace it (the old link is deactivated first);
 *  - a request is marked paid only from provider data (webhook or API), and only once;
 *  - an expired link is deactivated like a cancellation: only after checking it was not paid;
 *  - refunds never exceed the payment: every refund (also one in progress) reserves its amount,
 *    and a refund key from the staff screen makes a retry replay the same provider refund;
 *  - notification emails are sent once per state change (after the conditional update that made it)
 *    and a mail failure never undoes or blocks the change; it is recorded as an event.
 */
final class PaymentRequestService
{
    /** How long one creation attempt holds the lock before it counts as unconfirmed. */
    public const LOCK_SECONDS = 120;

    /** Choices for how long a new link stays payable; 0 = no expiry. */
    public const EXPIRY_OPTIONS = [7, 14, 30, 90, 0];
    public const DEFAULT_EXPIRY_DAYS = 14;

    /** A reminder goes this many days before the link expires, or after this many days without expiry. */
    public const REMINDER_DAYS_BEFORE_EXPIRY = 3;
    public const REMINDER_DAYS_WITHOUT_EXPIRY = 7;

    public const REFUND_REASONS = [
        'requested_by_customer' => 'Requested by the member',
        'duplicate' => 'Duplicate payment',
        'other' => 'Other',
    ];

    private Notifier $notifier;

    public function __construct(private Repository $repo, private ?Provider $provider, ?Notifier $notifier = null)
    {
        $this->notifier = $notifier ?? new Notifier();
    }

    public function provider(): ?Provider
    {
        return $this->provider;
    }

    public function repository(): Repository
    {
        return $this->repo;
    }

    /**
     * Validates the form and returns what staff must check before creating the link.
     * Changes nothing.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function preview(array $input, int $userId): array
    {
        $this->requireCap($userId, CAP_MANAGE);
        $data = $this->validate($input);

        return [
            'request' => [
                'request_type' => $data['request_type'],
                'request_type_label' => RequestType::label($data['request_type']),
                'reference_label' => RequestType::referenceLabel($data['request_type']),
                'member_name' => $data['member_name'],
                'member_reference' => $data['member_reference'],
                'amount_pence' => $data['amount_pence'],
                'amount_formatted' => Money::format($data['amount_pence']),
                'currency' => 'GBP',
                'email' => $data['email'],
                'secretary_approved' => $data['secretary_approved'],
                'expires_in_days' => $data['expires_in_days'],
                'expires_at' => $data['expires_in_days'] ? gmdate('c', time() + $data['expires_in_days'] * DAY_IN_SECONDS) : null,
                'reminder' => $data['reminder'],
                'remind_at' => $data['reminder'] ? gmdate('c', time() + self::reminderOffset($data['expires_in_days'])) : null,
                'fee_basis' => $data['fee_basis'],
            ],
            'open_requests' => array_map(static fn (PaymentRequest $r) => $r->toArray(), $this->repo->findOpenFor($data['request_type'], $data['member_reference'], $data['member_name'])),
            'recently_paid' => array_map(static fn (PaymentRequest $r) => $r->toArray(), $this->repo->findRecentlyPaidFor($data['request_type'], $data['member_reference'], $data['member_name'])),
            'idempotency_key' => wp_generate_uuid4(),
            'provider' => $this->provider ? ['label' => $this->provider->label(), 'mode' => $this->provider->mode()] : null,
        ];
    }

    /**
     * @param array<string, mixed> $input Form fields plus idempotency_key and, when replacing, replace_request_ids.
     */
    public function create(array $input, int $userId): PaymentRequest
    {
        $this->requireCap($userId, CAP_MANAGE);
        $data = $this->validate($input);

        $key = isset($input['idempotency_key']) ? (string) $input['idempotency_key'] : '';
        if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $key)) {
            throw new ServiceException('invalid_idempotency_key', 'This form has expired. Please review the details again.', 400);
        }

        $existing = $this->repo->findByIdempotencyKey($key);
        if ($existing) {
            return $this->sameSubmission($existing, $data);
        }

        $provider = $this->requireProvider();

        $open = $this->repo->findOpenFor($data['request_type'], $data['member_reference'], $data['member_name']);
        $replaceIds = array_map('intval', (array) ($input['replace_request_ids'] ?? []));
        foreach ($open as $o) {
            if (!in_array($o->id, $replaceIds, true)) {
                throw new ServiceException(
                    'open_request_exists',
                    sprintf('%s already has an open payment request (%s). Confirm that it should be cancelled and replaced.', $data['member_name'], $o->public_id),
                    409,
                    ['open_requests' => array_map(static fn (PaymentRequest $r) => $r->toArray(), $open)]
                );
            }
            if ($o->status === PaymentRequest::STATUS_CREATING) {
                throw new ServiceException(
                    'previous_request_unconfirmed',
                    sprintf('Payment request %s is still being created. Open it and retry or wait before replacing it.', $o->public_id),
                    409
                );
            }
        }

        $id = null;
        for ($i = 0; $i < 3 && $id === null; $i++) {
            $id = $this->repo->insert([
                'public_id' => self::newPublicId(),
                'idempotency_key' => $key,
                'pay_token' => bin2hex(random_bytes(20)),
                'request_type' => $data['request_type'],
                'member_reference' => $data['member_reference'],
                'member_name' => $data['member_name'],
                'amount_pence' => $data['amount_pence'],
                'currency' => 'GBP',
                'email' => $data['email'],
                'status' => PaymentRequest::STATUS_CREATING,
                'provider' => $provider->id(),
                'provider_mode' => $provider->mode(),
                'attempt' => 1,
                'secretary_approved' => $data['secretary_approved'] ? 1 : 0,
                'replaces_id' => $open ? $open[count($open) - 1]->id : null,
                'created_by' => $userId,
                'expires_at' => $data['expires_in_days'] ? Repository::now($data['expires_in_days'] * DAY_IN_SECONDS) : null,
                'remind_at' => $data['reminder'] ? Repository::now(self::reminderOffset($data['expires_in_days'])) : null,
                'locked_until' => Repository::now(self::LOCK_SECONDS),
            ]);
            if ($id === null) {
                // A concurrent submission with the same key won the insert.
                $existing = $this->repo->findByIdempotencyKey($key);
                if ($existing) {
                    return $this->sameSubmission($existing, $data);
                }
            }
        }
        if ($id === null) {
            throw new ServiceException('storage_error', 'The payment request could not be saved. Please try again.', 500);
        }

        $this->repo->addEvent($id, 'created', $userId, [
            'amount_pence' => $data['amount_pence'],
            'secretary_approved' => $data['secretary_approved'],
            'reminder' => $data['reminder'],
            'fee_basis' => $data['fee_basis'],
            'replaces' => array_map(static fn (PaymentRequest $r) => $r->public_id, $open),
        ]);

        return $this->performCreate($this->mustFind($id), $userId);
    }

    /** Retries a failed or unconfirmed creation. Safe to call repeatedly. */
    public function retry(int $id, int $userId): PaymentRequest
    {
        $this->requireCap($userId, CAP_MANAGE);
        $request = $this->mustFind($id);
        $provider = $this->requireProvider($request);

        if (!in_array($request->status, [PaymentRequest::STATUS_FAILED, PaymentRequest::STATUS_CREATING], true)) {
            return $request;
        }
        if ($request->status === PaymentRequest::STATUS_FAILED && $request->isExpired()) {
            throw new ServiceException('expired', 'This request has passed its expiry date. Cancel it and create a new one.', 409);
        }
        if ($request->status === PaymentRequest::STATUS_CREATING && !$request->isUnconfirmed()) {
            throw new ServiceException('in_progress', 'This payment link is being created. Please wait a moment and refresh.', 409);
        }
        if ($request->status === PaymentRequest::STATUS_CREATING && !$provider->canSafelyRepeat($request)) {
            throw new ServiceException(
                'retry_window_passed',
                sprintf('This request is too old to retry safely. In the %s dashboard, look for a payment link with metadata stj_request_id = %s and deactivate it if it exists, then cancel this request and create a new one.', $provider->label(), $request->public_id),
                409
            );
        }
        if (!$this->repo->claimRetry($request->id, self::LOCK_SECONDS)) {
            throw new ServiceException('in_progress', 'This payment request is already being processed. Please refresh.', 409);
        }
        $this->repo->addEvent($request->id, 'retry', $userId);

        return $this->performCreate($this->mustFind($id), $userId);
    }

    /** Deactivates the link. Refuses if the provider reports it as paid. */
    public function cancel(int $id, int $userId): PaymentRequest
    {
        $this->requireCap($userId, CAP_MANAGE);
        $request = $this->mustFind($id);
        $this->cancelRequest($request, $userId);
        return $this->mustFind($id);
    }

    /** Asks the provider whether the request has been paid and records the payment if so. */
    public function refreshStatus(int $id, int $userId): PaymentRequest
    {
        $this->requireCap($userId, CAP_VIEW);
        $request = $this->mustFind($id);
        if ($request->status === PaymentRequest::STATUS_PAID) {
            return $request->provider_payment_ref !== null ? $this->syncRefunds($request, $userId, null) : $request;
        }
        if ($request->provider_link_id === null) {
            return $request;
        }
        $provider = $this->requireProvider($request);
        try {
            $payment = $provider->fetchPayment($request);
        } catch (ProviderException $e) {
            throw new ServiceException('provider_error', 'Could not check the payment status: ' . $e->getMessage(), 502);
        }
        $this->repo->addEvent($request->id, 'status_checked', $userId, ['paid' => $payment !== null]);
        if ($payment) {
            return $this->recordPayment($request, $payment, 'status_check', null);
        }
        return $request;
    }

    /**
     * Records a payment confirmed by the provider (webhook or API). Idempotent.
     */
    public function recordPayment(PaymentRequest $request, PaymentResult $payment, string $source, ?string $providerEventId): PaymentRequest
    {
        $details = [
            'source' => $source,
            'payment_ref' => $payment->reference,
            'amount_pence' => $payment->amountPence,
            'currency' => $payment->currency,
        ];

        if ($payment->amountPence !== $request->amount_pence || strtoupper($payment->currency) !== $request->currency) {
            if ($this->repo->addEvent($request->id, 'payment_mismatch', null, $details, $providerEventId)) {
                $this->alertStaff($request, 'payment_mismatch', $details, $payment->reference);
            }
            return $request;
        }

        if ($request->status === PaymentRequest::STATUS_PAID) {
            if ($request->provider_payment_ref !== $payment->reference) {
                // A second, different payment for the same request: staff must refund one.
                if ($this->repo->addEvent($request->id, 'duplicate_payment', null, $details, $providerEventId)) {
                    $this->alertStaff($request, 'duplicate_payment', $details, $payment->reference);
                }
            }
            return $request;
        }

        $paidAt = gmdate('Y-m-d H:i:s', $payment->paidAt ?? time());
        $changed = $this->repo->transition($request->id, [
            PaymentRequest::STATUS_ACTIVE,
            PaymentRequest::STATUS_CANCELLED,
            PaymentRequest::STATUS_CREATING,
            PaymentRequest::STATUS_FAILED,
        ], [
            'status' => PaymentRequest::STATUS_PAID,
            'paid_at' => $paidAt,
            'provider_payment_ref' => $payment->reference,
            'locked_until' => null,
        ]);

        if ($changed) {
            $event = $request->status === PaymentRequest::STATUS_CANCELLED ? 'paid_after_cancel' : 'paid';
            $this->repo->addEvent($request->id, $event, null, $details, $providerEventId);
            // The link is single-use already; deactivating it as well is belt and braces.
            if ($this->provider && $this->provider->id() === $request->provider) {
                try {
                    $this->provider->deactivateLink($this->mustFind($request->id));
                } catch (ProviderException $e) {
                    $this->repo->addEvent($request->id, 'deactivate_after_payment_failed', null, ['error' => $e->getMessage()]);
                }
            }
            $this->notifyPaid($this->mustFind($request->id), $event);
        } else {
            // Another process recorded it first; re-read and treat as a duplicate notice if needed.
            return $this->recordPaymentAgainstFresh($request->id, $payment, $details, $providerEventId);
        }

        return $this->mustFind($request->id);
    }

    /**
     * The member came back from the provider's checkout: ask the provider straight away, so the pay page can
     * say "Payment received" without waiting for the webhook. Anyone with the pay link can trigger it, so it
     * changes state only from provider data (like a webhook) and asks the provider at most every 10 seconds
     * per request. Never throws.
     */
    public function confirmReturn(PaymentRequest $request): PaymentRequest
    {
        if ($request->status !== PaymentRequest::STATUS_ACTIVE || $request->provider_link_id === null || $this->provider === null
            || $request->provider !== $this->provider->id() || $request->provider_mode !== $this->provider->mode()) {
            return $request;
        }
        $flag = 'stj_paylinks_return_' . $request->id;
        if (get_transient($flag)) {
            return $request;
        }
        set_transient($flag, 1, 10);
        try {
            $payment = $this->provider->fetchPayment($request);
            return $payment ? $this->recordPayment($request, $payment, 'checkout_return', null) : $request;
        } catch (\Throwable $e) {
            return $request;
        }
    }

    /**
     * Sends the payment request email from WordPress (wp_mail, i.e. the site's configured mailer).
     * Uses the address stored on the request; it is not logged.
     */
    public function sendEmail(int $id, int $userId): PaymentRequest
    {
        $this->requireCap($userId, CAP_MANAGE);
        $request = $this->mustFind($id);
        if ($request->status !== PaymentRequest::STATUS_ACTIVE) {
            throw new ServiceException('not_active', 'Only an active payment link can be emailed.', 409);
        }
        if ($request->email === null) {
            throw new ServiceException('no_email', 'This request has no email address. Copy the email text into the club mailbox instead.', 409);
        }

        if (!$this->notifier->send($request->email, EmailTemplate::build($request))) {
            $this->repo->addEvent($request->id, 'email_failed', $userId);
            throw new ServiceException('email_failed', 'The email could not be sent. Copy the email text into the club mailbox instead.', 502);
        }
        $this->repo->addEvent($request->id, 'email_sent', $userId);
        return $request;
    }

    /**
     * Deactivates links whose expiry time has passed (run by the hourly cron job). Each one is
     * handled like a cancellation, so a link that was paid in the meantime is recorded as paid instead.
     *
     * @return int Number of requests expired.
     */
    public function expireDue(int $limit = 50): int
    {
        if ($this->provider === null) {
            return 0;
        }
        $count = 0;
        foreach ($this->repo->findExpired($limit) as $request) {
            if ($request->provider !== $this->provider->id() || $request->provider_mode !== $this->provider->mode()) {
                continue;
            }
            try {
                $this->cancelRequest($request, null, 'expired');
                $count++;
            } catch (ServiceException $e) {
                if ($e->errorCode() === 'already_paid') {
                    continue;
                }
                // Try again next hour; note it at most once a day so the history stays readable.
                $flag = 'stj_paylinks_expire_failed_' . $request->id;
                if (!get_transient($flag)) {
                    set_transient($flag, 1, DAY_IN_SECONDS);
                    $this->repo->addEvent($request->id, 'expire_failed', null, ['error' => $e->getMessage()]);
                }
            }
        }
        return $count;
    }

    /**
     * Emails the member a reminder for each active, unpaid request whose reminder is due (run by the
     * hourly cron job, after expiry). Each reminder is claimed before sending, so it goes at most once.
     *
     * @return int Number of reminders sent.
     */
    public function sendDueReminders(int $limit = 50): int
    {
        $sent = 0;
        foreach ($this->repo->findDueReminders($limit) as $request) {
            if ($request->isExpired() || !$this->repo->claimReminder($request->id)) {
                continue;
            }
            if ($request->email !== null && $this->notifier->send($request->email, EmailTemplate::reminder($request))) {
                $this->repo->addEvent($request->id, 'reminder_sent', null);
                $sent++;
            } else {
                $this->repo->addEvent($request->id, 'reminder_failed', null);
            }
        }
        return $sent;
    }

    /** Seconds from now until the reminder of a link valid for $expiryDays (0 = no expiry). */
    public static function reminderOffset(int $expiryDays): int
    {
        $days = $expiryDays > 0 ? $expiryDays - self::REMINDER_DAYS_BEFORE_EXPIRY : self::REMINDER_DAYS_WITHOUT_EXPIRY;
        return max(1, $days) * DAY_IN_SECONDS;
    }

    /**
     * Refunds part or all of a paid request through the provider.
     *
     * @param array<string, mixed> $input amount (pounds), reason, note, idempotency_key (from the staff screen)
     */
    public function refund(int $id, array $input, int $userId): PaymentRequest
    {
        $this->requireCap($userId, CAP_REFUND);
        $request = $this->mustFind($id);
        $provider = $this->requireProvider($request);

        $clientKey = isset($input['idempotency_key']) ? (string) $input['idempotency_key'] : '';
        if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $clientKey)) {
            throw new ServiceException('invalid_idempotency_key', 'This form has expired. Please reload and try again.', 400);
        }
        $data = $this->validateRefund($input, $request);
        $key = 'stj-refund:' . $clientKey;

        $row = $this->repo->findRefundByKey($key);
        if (!$row) {
            if ($request->status !== PaymentRequest::STATUS_PAID) {
                throw new ServiceException('not_paid', 'Only a paid request can be refunded.', 409);
            }
            $remaining = $request->amount_pence - $this->repo->reservedRefundPence($request->id);
            if ($data['amount_pence'] > $remaining) {
                throw new ValidationException(['amount' => $remaining > 0
                    ? 'At most ' . Money::format($remaining) . ' can still be refunded.'
                    : 'This payment has already been refunded in full (or a refund is in progress).']);
            }
            $insertId = $this->repo->insertRefund([
                'request_id' => $request->id,
                'idempotency_key' => $key,
                'amount_pence' => $data['amount_pence'],
                'reason' => $data['reason'],
                'note' => $data['note'],
                'status' => 'requested',
                'created_by' => $userId,
            ]);
            $row = $this->repo->findRefundByKey($key);
            if ($insertId !== null && $row && $this->repo->reservedRefundPence($request->id) > $request->amount_pence) {
                // Another refund was reserved at the same moment: back out rather than risk refunding too much.
                $this->repo->updateRefund((int) $row->id, ['status' => 'failed', 'last_error' => 'Another refund was being made at the same time.']);
                throw new ServiceException('refund_conflict', 'Another refund for this payment was being made at the same time. Refresh and check before trying again.', 409);
            }
        }
        if (!$row) {
            throw new ServiceException('storage_error', 'The refund could not be saved. Please try again.', 500);
        }
        if ((int) $row->request_id !== $request->id || (int) $row->amount_pence !== $data['amount_pence']) {
            throw new ServiceException('idempotency_mismatch', 'This refund form was already submitted with different details. Reload and start again.', 409);
        }
        switch ($row->status) {
            case 'succeeded':
            case 'pending':
                return $request; // already done: a double click or a repeated submit
            case 'failed':
                throw new ServiceException('refund_failed', 'This refund was refused: ' . ($row->last_error ?: 'unknown error') . ' Reload to start a new one.', 409);
        }

        $providerKey = $request->providerIdempotencyKey('refund:' . $clientKey);
        try {
            $result = $provider->refund($request, (int) $row->amount_pence, (string) $row->reason, $providerKey);
        } catch (ProviderException $e) {
            if ($e->isDefinitive()) {
                $this->repo->updateRefund((int) $row->id, ['status' => 'failed', 'last_error' => self::truncate($e->getMessage())]);
                $this->repo->addEvent($request->id, 'refund_failed', $userId, ['amount_pence' => (int) $row->amount_pence, 'error' => $e->getMessage()]);
                throw new ServiceException('refund_failed', 'The refund was refused: ' . $e->getMessage(), 409);
            }
            $this->repo->updateRefund((int) $row->id, ['status' => 'unconfirmed', 'last_error' => self::truncate($e->getMessage())]);
            $this->repo->addEvent($request->id, 'refund_unconfirmed', $userId, ['amount_pence' => (int) $row->amount_pence, 'error' => $e->getMessage()]);
            throw new ServiceException(
                'refund_unconfirmed',
                'The payment provider did not confirm the refund (' . $e->getMessage() . '). Press "Refund" again: it repeats the same request and cannot refund twice.',
                502,
                ['idempotency_key' => $clientKey]
            );
        }

        $this->applyRefundResult((int) $row->id, $result);
        $this->repo->addEvent($request->id, $result->status === RefundResult::STATUS_FAILED ? 'refund_failed' : 'refunded', $userId, [
            'amount_pence' => $result->amountPence,
            'reason' => (string) $row->reason,
            'refund_id' => $result->id,
            'status' => $result->status,
        ]);
        $this->repo->recomputeRefunded($request->id);
        return $this->mustFind($request->id);
    }

    /**
     * Brings the request's refunds in line with the provider, including refunds made in the provider's
     * dashboard and status changes of pending refunds. Safe to call any number of times.
     */
    public function syncRefunds(PaymentRequest $request, ?int $userId, ?string $providerEventId): PaymentRequest
    {
        $provider = $this->requireProvider($request);
        try {
            $refunds = $provider->fetchRefunds($request);
        } catch (ProviderException $e) {
            throw new ServiceException('provider_error', 'Could not check the refunds: ' . $e->getMessage(), 502);
        }
        foreach ($refunds as $refund) {
            $row = $this->repo->findRefundByProviderId($refund->id)
                ?? ($refund->key !== null ? $this->findRefundRowForProviderKey($request, $refund->key) : null);
            if ($row) {
                if ($row->status !== $refund->status || $row->provider_refund_id !== $refund->id) {
                    $this->applyRefundResult((int) $row->id, $refund);
                }
                continue;
            }
            $this->repo->insertRefund([
                'request_id' => $request->id,
                'idempotency_key' => 'provider:' . $refund->id,
                'amount_pence' => $refund->amountPence,
                'reason' => 'other',
                'note' => 'Made in the ' . $provider->label() . ' dashboard',
                'status' => $refund->status,
                'provider_refund_id' => $refund->id,
                'created_by' => null,
            ]);
            $found = [
                'amount_pence' => $refund->amountPence,
                'refund_id' => $refund->id,
                'status' => $refund->status,
            ];
            if ($this->repo->addEvent($request->id, 'refund_found', $userId, $found, $providerEventId !== null ? $providerEventId . ':' . $refund->id : null)) {
                $this->alertStaff($request, 'refund_found', $found, $refund->id);
            }
        }
        $this->repo->recomputeRefunded($request->id);
        return $this->mustFind($request->id);
    }

    public function findByProviderLink(string $provider, string $linkId): ?PaymentRequest
    {
        return $this->repo->findByProviderLinkId($provider, $linkId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function sameSubmission(PaymentRequest $existing, array $data): PaymentRequest
    {
        if (
            $existing->request_type !== $data['request_type']
            || $existing->member_reference !== $data['member_reference']
            || $existing->member_name !== $data['member_name']
            || $existing->amount_pence !== $data['amount_pence']
        ) {
            throw new ServiceException(
                'idempotency_mismatch',
                'This form was already submitted with different details. Please start a new payment request.',
                409
            );
        }
        return $existing;
    }

    private function performCreate(PaymentRequest $request, int $userId): PaymentRequest
    {
        $provider = $this->requireProvider($request);

        // Replacing: deactivate the earlier open requests for this reference before a new link exists.
        if ($request->replaces_id !== null) {
            foreach ($this->repo->findOpenFor($request->request_type, $request->member_reference, $request->member_name) as $older) {
                if ($older->id >= $request->id) {
                    continue;
                }
                try {
                    $this->cancelRequest($older, $userId);
                } catch (ServiceException $e) {
                    $this->repo->transition($request->id, [PaymentRequest::STATUS_CREATING], [
                        'status' => PaymentRequest::STATUS_FAILED,
                        'locked_until' => null,
                        'last_error' => self::truncate(sprintf('Previous request %s could not be cancelled: %s', $older->public_id, $e->getMessage())),
                    ]);
                    $this->repo->addEvent($request->id, 'replace_failed', $userId, ['previous' => $older->public_id, 'error' => $e->getMessage()]);
                    return $this->mustFind($request->id);
                }
            }
        }

        try {
            $link = $provider->createLink($request);
        } catch (ProviderException $e) {
            if ($e->isDefinitive()) {
                $this->repo->transition($request->id, [PaymentRequest::STATUS_CREATING], [
                    'status' => PaymentRequest::STATUS_FAILED,
                    'locked_until' => null,
                    'last_error' => self::truncate($e->getMessage()),
                ]);
                $this->repo->addEvent($request->id, 'create_failed', $userId, ['error' => $e->getMessage()]);
            } else {
                // Outcome unknown: keep 'creating' but release the lock so a retry repeats the same attempt.
                $this->repo->transition($request->id, [PaymentRequest::STATUS_CREATING], [
                    'locked_until' => Repository::now(),
                    'last_error' => self::truncate('Not confirmed by the provider: ' . $e->getMessage()),
                ]);
                $this->repo->addEvent($request->id, 'create_unconfirmed', $userId, ['error' => $e->getMessage()]);
            }
            return $this->mustFind($request->id);
        }

        $this->repo->transition($request->id, [PaymentRequest::STATUS_CREATING], [
            'status' => PaymentRequest::STATUS_ACTIVE,
            'provider_link_id' => $link->id,
            'provider_url' => $link->url,
            'locked_until' => null,
            'last_error' => null,
        ]);
        $this->repo->addEvent($request->id, 'link_created', $userId, ['link_id' => $link->id, 'attempt' => $request->attempt]);

        return $this->mustFind($request->id);
    }

    private function cancelRequest(PaymentRequest $request, ?int $userId, string $event = 'cancelled'): void
    {
        switch ($request->status) {
            case PaymentRequest::STATUS_CANCELLED:
                return;
            case PaymentRequest::STATUS_PAID:
                throw new ServiceException('already_paid', sprintf('Payment request %s has already been paid and cannot be cancelled.', $request->public_id), 409);
            case PaymentRequest::STATUS_CREATING:
                throw new ServiceException(
                    'creation_unconfirmed',
                    sprintf('Payment request %s has not been confirmed by the provider yet. Retry it first, so that any link already created can be deactivated.', $request->public_id),
                    409
                );
            case PaymentRequest::STATUS_FAILED:
                if ($this->repo->transition($request->id, [PaymentRequest::STATUS_FAILED], ['status' => PaymentRequest::STATUS_CANCELLED, 'cancelled_at' => Repository::now()])) {
                    $this->repo->addEvent($request->id, $event, $userId);
                }
                return;
        }

        $provider = $this->requireProvider($request);
        try {
            $payment = $provider->fetchPayment($request);
        } catch (ProviderException $e) {
            throw new ServiceException('provider_error', 'Could not check the payment status before cancelling: ' . $e->getMessage(), 502);
        }
        if ($payment) {
            $this->recordPayment($request, $payment, 'cancel_check', null);
            throw new ServiceException('already_paid', sprintf('Payment request %s has already been paid and cannot be cancelled.', $request->public_id), 409);
        }

        try {
            $provider->deactivateLink($request);
        } catch (ProviderException $e) {
            throw new ServiceException('provider_error', 'The payment link could not be deactivated: ' . $e->getMessage(), 502);
        }

        if ($this->repo->transition($request->id, [PaymentRequest::STATUS_ACTIVE], ['status' => PaymentRequest::STATUS_CANCELLED, 'cancelled_at' => Repository::now()])) {
            $this->repo->addEvent($request->id, $event, $userId, ['link_id' => $request->provider_link_id]);
        }
    }

    /** Tells staff, and the member (receipt), that the request has been paid. */
    private function notifyPaid(PaymentRequest $request, string $event): void
    {
        $staff = $this->notifier->staffRecipients($request);
        if ($staff) {
            $ok = $this->notifier->send($staff, EmailTemplate::staffPaid($request, $event));
            $this->repo->addEvent($request->id, $ok ? 'staff_notified' : 'staff_notify_failed', null, ['recipients' => count($staff)]);
        }
        // No receipt for a payment after cancellation: staff may refund it and should talk to the member first.
        if ($event === 'paid' && $request->email !== null && Notifier::memberReceiptsEnabled()) {
            $ok = $this->notifier->send($request->email, EmailTemplate::receipt($request));
            $this->repo->addEvent($request->id, $ok ? 'receipt_sent' : 'receipt_failed', null);
        }
    }

    /**
     * Emails staff about something that needs checking. The same problem (event + provider reference)
     * is reported once, even when it is seen again through a status check that has no provider event id.
     *
     * @param array<string, mixed> $details
     */
    private function alertStaff(PaymentRequest $request, string $event, array $details, string $reference): void
    {
        $mail = EmailTemplate::staffAlert($request, $event, $details);
        $staff = $this->notifier->staffRecipients($request);
        if ($mail === null || !$staff) {
            return;
        }
        $flag = 'stj_paylinks_alert_' . md5($request->id . '|' . $event . '|' . $reference);
        if (get_transient($flag)) {
            return;
        }
        set_transient($flag, 1, 30 * DAY_IN_SECONDS);
        $ok = $this->notifier->send($staff, $mail);
        $this->repo->addEvent($request->id, $ok ? 'staff_alerted' : 'staff_notify_failed', null, ['about' => $event, 'recipients' => count($staff)]);
    }

    /**
     * @param array<string, mixed> $details
     */
    private function recordPaymentAgainstFresh(int $id, PaymentResult $payment, array $details, ?string $providerEventId): PaymentRequest
    {
        $fresh = $this->mustFind($id);
        if ($fresh->status === PaymentRequest::STATUS_PAID && $fresh->provider_payment_ref !== $payment->reference) {
            if ($this->repo->addEvent($id, 'duplicate_payment', null, $details, $providerEventId)) {
                $this->alertStaff($fresh, 'duplicate_payment', $details, $payment->reference);
            }
        }
        return $fresh;
    }

    /** Our refund rows store "stj-refund:<client key>"; the provider echoes the provider idempotency key. */
    private function findRefundRowForProviderKey(PaymentRequest $request, string $providerKey): ?object
    {
        $prefix = 'stj:' . $request->idempotency_key . ':' . $request->attempt . ':refund:';
        return str_starts_with($providerKey, $prefix) ? $this->repo->findRefundByKey('stj-refund:' . substr($providerKey, strlen($prefix))) : null;
    }

    private function applyRefundResult(int $rowId, RefundResult $result): void
    {
        $this->repo->updateRefund($rowId, [
            'status' => $result->status,
            'provider_refund_id' => $result->id,
            'last_error' => $result->status === RefundResult::STATUS_FAILED ? 'The payment provider reported the refund as failed.' : null,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{amount_pence: int, reason: string, note: ?string}
     */
    private function validateRefund(array $input, PaymentRequest $request): array
    {
        $errors = [];
        $pence = Money::parseToPence((string) ($input['amount'] ?? ''));
        if ($pence === null || $pence < 1) {
            $errors['amount'] = 'Enter the amount to refund in pounds, for example 25.00.';
        } elseif ($pence > $request->amount_pence) {
            $errors['amount'] = 'A refund cannot be more than the payment (' . Money::format($request->amount_pence) . ').';
        }
        $reason = (string) ($input['reason'] ?? '');
        if (!isset(self::REFUND_REASONS[$reason])) {
            $errors['reason'] = 'Choose a reason.';
        }
        $note = trim(preg_replace('/\s+/', ' ', (string) ($input['note'] ?? '')) ?? '');
        if (mb_strlen($note) > 200) {
            $errors['note'] = 'Keep the note under 200 characters.';
        } elseif ($reason === 'other' && $note === '') {
            $errors['note'] = 'Say briefly why this payment is being refunded.';
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return ['amount_pence' => (int) $pence, 'reason' => $reason, 'note' => $note !== '' ? $note : null];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{request_type: string, member_name: string, member_reference: string, amount_pence: int, email: ?string, secretary_approved: bool, expires_in_days: int, reminder: bool, fee_basis: ?string}
     */
    public function validate(array $input): array
    {
        $errors = [];

        $type = isset($input['request_type']) ? (string) $input['request_type'] : '';
        if (!RequestType::isValid($type)) {
            $errors['request_type'] = 'Choose what the payment is for.';
        }

        $name = preg_replace('/\s+/', ' ', trim(sanitize_text_field((string) ($input['member_name'] ?? '')))) ?? '';
        if ($name === '') {
            $errors['member_name'] = 'Enter the name of the person paying.';
        } elseif (mb_strlen($name) > 100) {
            $errors['member_name'] = 'Use up to 100 characters.';
        }

        // Optional: a membership number or booking reference, if the club has one for this payment.
        $reference = preg_replace('/\s+/', ' ', trim((string) ($input['member_reference'] ?? ''))) ?? '';
        if ($reference !== '' && (strlen($reference) > 40 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \/._-]*$/', $reference))) {
            $errors['member_reference'] = 'Use up to 40 letters, numbers, spaces, slashes, dots, hyphens or underscores.';
        }

        $amountText = (string) ($input['amount'] ?? '');
        $pence = Money::parseToPence($amountText);
        if ($pence === null) {
            $errors['amount'] = 'Enter an amount in pounds, for example 1125.00.';
        } elseif ($pence < Money::MIN_PENCE) {
            $errors['amount'] = 'The amount must be at least ' . Money::format(Money::MIN_PENCE) . '.';
        } elseif ($pence > Money::maxPence()) {
            $errors['amount'] = 'The amount must not be more than ' . Money::format(Money::maxPence()) . '.';
        }

        $email = trim((string) ($input['email'] ?? ''));
        if ($email !== '' && !is_email($email)) {
            $errors['email'] = 'Enter a valid email address, or leave it blank.';
        }

        $expiry = $input['expires_in_days'] ?? self::DEFAULT_EXPIRY_DAYS;
        $expiry = is_numeric($expiry) ? (int) $expiry : -1;
        if (!in_array($expiry, self::EXPIRY_OPTIONS, true)) {
            $errors['expires_in_days'] = 'Choose how long the link stays valid.';
        }

        $reminder = filter_var($input['reminder'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($reminder && $email === '') {
            $errors['reminder'] = 'Add the member\'s email address to send a reminder, or untick the reminder.';
        }

        // What the amount is made of, when staff used the fee calculator. Shown back and kept in the history only.
        $basis = trim(preg_replace('/\s+/', ' ', sanitize_text_field((string) ($input['fee_basis'] ?? ''))) ?? '');
        if (mb_strlen($basis) > 160 || ($basis !== '' && !RequestType::isMembership($type))) {
            $basis = '';
        }

        $approved = filter_var($input['secretary_approved'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (RequestType::isValid($type) && RequestType::requiresSecretaryApproval($type) && !$approved) {
            $errors['secretary_approved'] = 'Confirm that the Club Secretary has approved this new membership.';
        }

        if ($errors) {
            throw new ValidationException($errors);
        }

        return [
            'request_type' => $type,
            'member_name' => $name,
            'member_reference' => $reference,
            'amount_pence' => (int) $pence,
            'email' => $email !== '' ? strtolower($email) : null,
            'secretary_approved' => (bool) $approved,
            'expires_in_days' => $expiry,
            'reminder' => (bool) $reminder,
            'fee_basis' => $basis !== '' ? $basis : null,
        ];
    }

    private function requireCap(int $userId, string $cap): void
    {
        if ($userId <= 0 || !user_can($userId, $cap)) {
            throw new ServiceException('forbidden', 'You do not have permission to manage payment links.', 403);
        }
    }

    private function requireProvider(?PaymentRequest $request = null): Provider
    {
        if ($this->provider === null) {
            throw new ServiceException('no_provider', 'No payment provider is configured. Please contact the website administrator.', 503);
        }
        if ($request !== null && ($request->provider !== $this->provider->id() || $request->provider_mode !== $this->provider->mode())) {
            throw new ServiceException(
                'provider_changed',
                sprintf('This request was created with %s (%s mode), which is no longer the configured provider. Manage it in that provider\'s dashboard.', $request->provider, $request->provider_mode),
                409
            );
        }
        return $this->provider;
    }

    private function mustFind(int $id): PaymentRequest
    {
        $request = $this->repo->find($id);
        if (!$request) {
            throw new ServiceException('not_found', 'Payment request not found.', 404);
        }
        return $request;
    }

    private static function newPublicId(): string
    {
        // Unambiguous characters only, so the id can be read out over the phone.
        $alphabet = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';
        $suffix = '';
        for ($i = 0; $i < 5; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return 'STJ-' . gmdate('ymd') . '-' . $suffix;
    }

    private static function truncate(string $s): string
    {
        return mb_substr($s, 0, 250);
    }
}
