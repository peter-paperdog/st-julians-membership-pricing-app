<?php

namespace StJulians\PaymentLinks\PublicPage;

use StJulians\PaymentLinks\Money;
use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\PaymentRequestService;
use StJulians\PaymentLinks\RequestType;

/**
 * The page on the club website that members open from the email:
 *   https://www.stjulians.co.uk/?stj_pay=<token>
 * It shows what is being paid and forwards to the provider's hosted checkout only while the
 * request is active. It shows no personal data beyond the reference the member already knows.
 */
final class PayPage
{
    public function __construct(private PaymentRequestService $service)
    {
    }

    public function maybeRender(): void
    {
        if (!isset($_GET['stj_pay'])) {
            return;
        }
        $token = sanitize_text_field(wp_unslash((string) $_GET['stj_pay']));
        $request = $this->service->repository()->findByPayToken($token);
        if (!$request) {
            Layout::send('Payment link not found', '<h1>Payment link not found</h1><p class="status">This payment link is not valid. Please check the link in your email or contact the club office.</p>', 404);
        }

        if (isset($_GET['go']) && $request->status === PaymentRequest::STATUS_ACTIVE && !$request->isExpired() && $request->provider_url) {
            wp_redirect($request->provider_url, 303, 'St Julians Payment Links');
            exit;
        }

        Layout::send('Payment request', self::body($request));
    }

    public static function body(PaymentRequest $r): string
    {
        $type = esc_html(RequestType::label($r->request_type));
        $refLabel = esc_html(RequestType::referenceLabel($r->request_type));
        $ref = esc_html($r->member_reference);
        $amount = esc_html(Money::format($r->amount_pence));
        $id = esc_html($r->public_id);

        $details = <<<HTML
<dl>
  <div class="row"><dt>Payment for</dt><dd>{$type}</dd></div>
  <div class="row"><dt>{$refLabel}</dt><dd>{$ref}</dd></div>
  <div class="row"><dt>Payment request</dt><dd>{$id}</dd></div>
  <div class="row amount"><dt>Amount</dt><dd>{$amount} GBP</dd></div>
</dl>
HTML;

        if ($r->status === PaymentRequest::STATUS_ACTIVE && $r->isExpired()) {
            return "<h1>Payment link expired</h1>{$details}<p class=\"status\">This payment link has expired. If you still need to pay, please contact the club office for a new link.</p>";
        }

        switch ($r->status) {
            case PaymentRequest::STATUS_ACTIVE:
                $go = esc_url(add_query_arg(['stj_pay' => $r->pay_token, 'go' => '1'], home_url('/')));
                $test = $r->provider_mode !== 'live' ? '<div class="banner">Test mode – no real payment will be taken.' . ($r->provider === 'stripe' ? ' Use a Stripe test card such as 4242 4242 4242 4242.' : '') . '</div>' : '';
                return "{$test}<h1>Payment request</h1>{$details}<a class=\"button\" href=\"{$go}\" rel=\"noreferrer\">Pay {$amount} securely</a>"
                    . '<p class="note">You will be taken to our payment provider\'s secure page to pay by card. The club never sees or stores your card details. This link can be used for one payment only'
                    . ($r->expires_at ? ' and is valid until ' . esc_html(self::date($r->expires_at)) : '') . '.</p>';
            case PaymentRequest::STATUS_PAID:
                return "<h1>Payment received</h1>{$details}<p class=\"status\">Thank you. This payment has been received, so there is nothing more to pay.</p>";
            case PaymentRequest::STATUS_CREATING:
                return "<h1>Payment request</h1>{$details}<p class=\"status\">This payment link is not ready yet. Please try again in a few minutes or contact the club office.</p>";
            default:
                return "<h1>Payment link no longer active</h1>{$details}<p class=\"status\">This payment link is no longer active. If you still need to pay, please contact the club office for a new link.</p>";
        }
    }

    /** A UTC MySQL datetime as a UK date, e.g. "22 December 2026". */
    public static function date(string $mysqlUtc): string
    {
        return wp_date('j F Y', (int) strtotime($mysqlUtc . ' UTC'), new \DateTimeZone('Europe/London'));
    }
}
