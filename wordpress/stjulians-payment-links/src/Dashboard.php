<?php

namespace StJulians\PaymentLinks;

/**
 * The staff landing view: this month's money, what is unpaid or about to expire, the latest payments, and
 * the requests someone should look at. One provider mode at a time, like the report.
 */
final class Dashboard
{
    /** Alerts stay on the dashboard this long after they happened. */
    public const ATTENTION_DAYS = 14;
    public const EXPIRING_DAYS = 3;

    /** Events that need a person, with what to tell them. */
    public const ALERTS = [
        'paid_after_cancel' => 'Paid after it was cancelled: keep or refund',
        'payment_mismatch' => 'Payment of the wrong amount: check in the provider dashboard',
        'duplicate_payment' => 'Paid twice: refund one payment',
        'deactivate_after_payment_failed' => 'Link could not be deactivated after payment',
        'expire_failed' => 'Expired link could not be deactivated',
        'staff_notify_failed' => 'Staff email could not be sent',
        'receipt_failed' => 'Receipt email could not be sent',
        'reminder_failed' => 'Reminder email could not be sent',
        'refund_failed' => 'Refund refused',
    ];

    public function __construct(private Repository $repo)
    {
    }

    /** @return array<string, mixed> */
    public function build(string $mode, ?int $now = null): array
    {
        $now = $now ?? time();
        $tz = new \DateTimeZone('Europe/London');
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        $month = (new Report($this->repo))->summary($today->format('Y-m-01'), $today->format('Y-m-t'), $mode);

        $expiring = $this->repo->findExpiringSoon($mode, self::EXPIRING_DAYS * DAY_IN_SECONDS);

        return [
            'mode' => $mode,
            'month' => ['label' => $today->format('F Y'), 'from' => $month['from'], 'to' => $month['to']] + $month['total'],
            'expiring' => array_map(static fn (PaymentRequest $r) => $r->toArray(), $expiring),
            'recent_paid' => array_map(static fn (PaymentRequest $r) => $r->toArray(), $this->repo->findRecentlyPaid($mode)),
            'attention' => $this->attention($mode, $now),
        ];
    }

    /**
     * Newest first, one line per request and reason.
     *
     * @return array<int, array{request: array<string, mixed>, reason: string, since: string|null}>
     */
    private function attention(string $mode, int $now): array
    {
        $items = [];
        foreach ($this->repo->findStuck($mode) as $r) {
            $reason = match (true) {
                $r->status === PaymentRequest::STATUS_FAILED => 'Link could not be created: retry or cancel',
                $r->status === PaymentRequest::STATUS_CREATING => 'Link not confirmed by the provider: retry',
                default => 'Expired but not deactivated yet: check that the hourly job runs',
            };
            $items[] = ['request_id' => $r->id, 'reason' => $reason, 'at' => $r->updated_at];
        }
        foreach ($this->repo->stuckRefunds($mode) as $f) {
            $items[] = ['request_id' => (int) $f->request_id, 'reason' => 'Refund of ' . Money::format((int) $f->amount_pence) . ' not confirmed: open it and press Refund again', 'at' => (string) $f->updated_at];
        }
        $since = gmdate('Y-m-d H:i:s', $now - self::ATTENTION_DAYS * DAY_IN_SECONDS);
        foreach ($this->repo->recentEvents(array_keys(self::ALERTS), $since, $mode) as $e) {
            $items[] = ['request_id' => (int) $e->request_id, 'reason' => self::ALERTS[$e->event], 'at' => (string) $e->created_at];
        }

        usort($items, static fn ($a, $b) => strcmp($b['at'], $a['at']));
        $out = [];
        $seen = [];
        foreach ($items as $item) {
            $key = $item['request_id'] . '|' . $item['reason'];
            $request = isset($seen[$key]) ? null : $this->repo->find($item['request_id']);
            $seen[$key] = true;
            if ($request) {
                $out[] = ['request' => $request->toArray(), 'reason' => $item['reason'], 'since' => gmdate('c', (int) strtotime($item['at'] . ' UTC'))];
            }
        }
        return array_slice($out, 0, 20);
    }
}
