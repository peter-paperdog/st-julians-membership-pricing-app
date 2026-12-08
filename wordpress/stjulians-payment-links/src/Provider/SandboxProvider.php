<?php

namespace StJulians\PaymentLinks\Provider;

use StJulians\PaymentLinks\PaymentRequest;

/**
 * Local-only stand-in for a real provider, so the whole staff and member flow can be tried
 * without a provider account. Its checkout page (Sandbox\SandboxCheckout) takes no card details
 * and moves no money. ProviderFactory only enables it in 'local' or 'development' environments.
 */
final class SandboxProvider implements Provider
{
    public function id(): string
    {
        return 'sandbox';
    }

    public function label(): string
    {
        return 'Local sandbox';
    }

    public function mode(): string
    {
        return 'test';
    }

    public function createLink(PaymentRequest $request): LinkResult
    {
        $idemOption = 'stj_sbx_idem_' . md5($request->providerIdempotencyKey('link'));
        $linkId = 'sbxlink_' . bin2hex(random_bytes(8));
        // add_option is atomic on the unique option_name, like a provider idempotency key.
        if (!add_option($idemOption, $linkId, '', false)) {
            $linkId = (string) get_option($idemOption);
        } else {
            add_option(self::linkOption($linkId), [
                'active' => true,
                'amount_pence' => $request->amount_pence,
                'currency' => $request->currency,
                'request_id' => $request->public_id,
                'description' => $request->description(),
            ], '', false);
        }
        return new LinkResult($linkId, add_query_arg('stj_sandbox_checkout', $linkId, home_url('/')));
    }

    public function deactivateLink(PaymentRequest $request): void
    {
        $link = self::link((string) $request->provider_link_id);
        if ($link) {
            $link['active'] = false;
            update_option(self::linkOption((string) $request->provider_link_id), $link, false);
        }
    }

    public function fetchPayment(PaymentRequest $request): ?PaymentResult
    {
        $payment = get_option(self::paidOption((string) $request->provider_link_id));
        return is_array($payment) ? new PaymentResult($payment['reference'], (int) $payment['amount_pence'], $payment['currency'], (int) $payment['paid_at']) : null;
    }

    public function canSafelyRepeat(PaymentRequest $request): bool
    {
        return true;
    }

    public function refund(PaymentRequest $request, int $amountPence, string $reason, string $idempotencyKey): RefundResult
    {
        $option = 'stj_sbx_refund_' . md5($idempotencyKey);
        $refund = ['id' => 'sbxre_' . bin2hex(random_bytes(8)), 'amount' => $amountPence, 'key' => $idempotencyKey];
        if (!add_option($option, $refund, '', false)) {
            $refund = (array) get_option($option); // same key: replay the earlier refund
        } else {
            $all = (array) get_option(self::refundsOption($request), []);
            $all[] = $refund;
            update_option(self::refundsOption($request), $all, false);
        }
        return new RefundResult($refund['id'], (int) $refund['amount'], RefundResult::STATUS_SUCCEEDED, $refund['key']);
    }

    public function fetchRefunds(PaymentRequest $request): array
    {
        return array_map(
            static fn (array $r) => new RefundResult($r['id'], (int) $r['amount'], RefundResult::STATUS_SUCCEEDED, $r['key'] ?? null),
            (array) get_option(self::refundsOption($request), [])
        );
    }

    private static function refundsOption(PaymentRequest $request): string
    {
        return 'stj_sbx_refunds_' . md5((string) $request->provider_payment_ref);
    }

    /** @return array<string, mixed>|null */
    public static function link(string $linkId): ?array
    {
        if (!preg_match('/^sbxlink_[a-f0-9]{16}$/', $linkId)) {
            return null;
        }
        $link = get_option(self::linkOption($linkId));
        return is_array($link) ? $link : null;
    }

    /**
     * Records a sandbox payment. Returns null if the link is inactive or was already paid,
     * so a link can be paid at most once.
     */
    public static function pay(string $linkId): ?PaymentResult
    {
        $link = self::link($linkId);
        if (!$link || !$link['active']) {
            return null;
        }
        $payment = [
            'reference' => 'sbxpay_' . bin2hex(random_bytes(8)),
            'amount_pence' => (int) $link['amount_pence'],
            'currency' => (string) $link['currency'],
            'paid_at' => time(),
        ];
        if (!add_option(self::paidOption($linkId), $payment, '', false)) {
            return null;
        }
        $link['active'] = false;
        update_option(self::linkOption($linkId), $link, false);
        return new PaymentResult($payment['reference'], $payment['amount_pence'], $payment['currency'], $payment['paid_at']);
    }

    public static function isPaid(string $linkId): bool
    {
        return is_array(get_option(self::paidOption($linkId)));
    }

    private static function linkOption(string $linkId): string
    {
        return 'stj_sbx_link_' . $linkId;
    }

    private static function paidOption(string $linkId): string
    {
        return 'stj_sbx_paid_' . $linkId;
    }
}
