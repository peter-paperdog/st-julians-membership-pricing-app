<?php

namespace StJulians\PaymentLinks;

/**
 * One row of the payment requests table.
 */
final class PaymentRequest
{
    public const STATUS_CREATING = 'creating';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_FAILED = 'failed';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';

    /** Statuses in which the request may still lead to a payment link being paid. */
    public const OPEN_STATUSES = [self::STATUS_CREATING, self::STATUS_ACTIVE, self::STATUS_FAILED];

    public int $id;
    public string $public_id;
    public string $idempotency_key;
    /** Unguessable token for the member-facing page on the club website. */
    public string $pay_token;
    public string $request_type;
    /** Optional membership number or booking reference ('' when there is none). */
    public string $member_reference;
    /** Who is paying, as staff typed it. Requests made before names were recorded have ''. */
    public string $member_name;
    public int $amount_pence;
    public string $currency;
    public ?string $email;
    public string $status;
    public string $provider;
    public string $provider_mode;
    public ?string $provider_link_id;
    public ?string $provider_url;
    public ?string $provider_payment_ref;
    public int $attempt;
    public bool $secretary_approved;
    public ?int $replaces_id;
    public int $created_by;
    public string $created_at;
    public string $updated_at;
    public ?string $locked_until;
    public ?string $paid_at;
    public ?string $cancelled_at;
    /** After this (UTC) the link is deactivated by the expiry job and the pay page stops forwarding. */
    public ?string $expires_at;
    /** Refunds that succeeded or are on their way back to the member. */
    public int $refunded_pence;
    /** When to email the member a reminder if the link is still unpaid (null: no reminder). */
    public ?string $remind_at;
    public ?string $reminded_at;
    public ?string $last_error;

    public static function fromRow(object $row): self
    {
        $r = new self();
        $r->id = (int) $row->id;
        $r->public_id = (string) $row->public_id;
        $r->idempotency_key = (string) $row->idempotency_key;
        $r->pay_token = (string) $row->pay_token;
        $r->request_type = (string) $row->request_type;
        $r->member_reference = (string) $row->member_reference;
        $r->member_name = (string) ($row->member_name ?? '');
        $r->amount_pence = (int) $row->amount_pence;
        $r->currency = (string) $row->currency;
        $r->email = $row->email !== null && $row->email !== '' ? (string) $row->email : null;
        $r->status = (string) $row->status;
        $r->provider = (string) $row->provider;
        $r->provider_mode = (string) $row->provider_mode;
        $r->provider_link_id = $row->provider_link_id ?: null;
        $r->provider_url = $row->provider_url ?: null;
        $r->provider_payment_ref = $row->provider_payment_ref ?: null;
        $r->attempt = (int) $row->attempt;
        $r->secretary_approved = (bool) (int) $row->secretary_approved;
        $r->replaces_id = $row->replaces_id !== null ? (int) $row->replaces_id : null;
        $r->created_by = (int) $row->created_by;
        $r->created_at = (string) $row->created_at;
        $r->updated_at = (string) $row->updated_at;
        $r->locked_until = $row->locked_until ?: null;
        $r->paid_at = $row->paid_at ?: null;
        $r->cancelled_at = $row->cancelled_at ?: null;
        $r->expires_at = ($row->expires_at ?? null) ?: null;
        $r->refunded_pence = (int) ($row->refunded_pence ?? 0);
        $r->remind_at = ($row->remind_at ?? null) ?: null;
        $r->reminded_at = ($row->reminded_at ?? null) ?: null;
        $r->last_error = $row->last_error ?: null;
        return $r;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expires_at !== null && strtotime($this->expires_at . ' UTC') <= ($now ?? time());
    }

    /** What can still be refunded, ignoring refunds that are in progress (see Repository::reservedRefundPence). */
    public function refundablePence(): int
    {
        return $this->status === self::STATUS_PAID ? max(0, $this->amount_pence - $this->refunded_pence) : 0;
    }

    /** A 'creating' row whose lock has expired: the provider call may or may not have succeeded. */
    public function isUnconfirmed(?int $now = null): bool
    {
        if ($this->status !== self::STATUS_CREATING) {
            return false;
        }
        $now = $now ?? time();
        return $this->locked_until === null || strtotime($this->locked_until . ' UTC') <= $now;
    }

    /** Idempotency key sent to the provider for one step of one attempt. */
    public function providerIdempotencyKey(string $step): string
    {
        return 'stj:' . $this->idempotency_key . ':' . $this->attempt . ':' . $step;
    }

    public function payPageUrl(): string
    {
        return add_query_arg('stj_pay', $this->pay_token, home_url('/'));
    }

    /** The name to show for this request: the member's name, or the reference for older requests without one. */
    public function displayName(): string
    {
        return $this->member_name !== '' ? $this->member_name : $this->member_reference;
    }

    public function description(): string
    {
        $parts = [Plugin::clubName(), RequestType::label($this->request_type), $this->displayName()];
        if ($this->member_name !== '' && $this->member_reference !== '') {
            $parts[] = RequestType::referenceLabel($this->request_type) . ' ' . $this->member_reference;
        }
        return implode(' – ', $parts) . ' (' . $this->public_id . ')';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $creator = get_userdata($this->created_by);
        return [
            'id' => $this->id,
            'public_id' => $this->public_id,
            'request_type' => $this->request_type,
            'request_type_label' => RequestType::label($this->request_type),
            'reference_label' => RequestType::referenceLabel($this->request_type),
            'member_reference' => $this->member_reference,
            'member_name' => $this->member_name,
            'display_name' => $this->displayName(),
            'amount_pence' => $this->amount_pence,
            'amount_formatted' => Money::format($this->amount_pence),
            'currency' => $this->currency,
            'email' => $this->email,
            'status' => $this->status,
            'unconfirmed' => $this->isUnconfirmed(),
            'provider' => $this->provider,
            'provider_mode' => $this->provider_mode,
            // Members get the club-site page; it forwards to the provider only while the link is active.
            'payment_url' => $this->status === self::STATUS_ACTIVE ? $this->payPageUrl() : null,
            'provider_url' => $this->status === self::STATUS_ACTIVE ? $this->provider_url : null,
            'provider_link_id' => $this->provider_link_id,
            'provider_payment_ref' => $this->provider_payment_ref,
            'secretary_approved' => $this->secretary_approved,
            'replaces_id' => $this->replaces_id,
            'created_by' => $creator ? $creator->display_name : null,
            'created_at' => self::isoUtc($this->created_at),
            'paid_at' => self::isoUtc($this->paid_at),
            'cancelled_at' => self::isoUtc($this->cancelled_at),
            'expires_at' => self::isoUtc($this->expires_at),
            'expired' => $this->isExpired(),
            'refunded_pence' => $this->refunded_pence,
            'refunded_formatted' => Money::format($this->refunded_pence),
            'refundable_pence' => $this->refundablePence(),
            'remind_at' => self::isoUtc($this->remind_at),
            'reminded_at' => self::isoUtc($this->reminded_at),
            'last_error' => $this->last_error,
        ];
    }

    private static function isoUtc(?string $mysql): ?string
    {
        return $mysql ? gmdate('c', (int) strtotime($mysql . ' UTC')) : null;
    }
}
