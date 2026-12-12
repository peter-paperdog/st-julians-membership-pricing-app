<?php

namespace StJulians\PaymentLinks\Sandbox;

use StJulians\PaymentLinks\Money;
use StJulians\PaymentLinks\PaymentRequestService;
use StJulians\PaymentLinks\Provider\SandboxProvider;
use StJulians\PaymentLinks\PublicPage\Layout;

/**
 * Stand-in for a provider's hosted checkout page on a local site. No card details, no money.
 * Paying here records the payment the same way a verified provider webhook would.
 */
final class SandboxCheckout
{
    public function __construct(private PaymentRequestService $service)
    {
    }

    public function maybeRender(): void
    {
        if (!isset($_GET['stj_sandbox_checkout'])) {
            return;
        }
        $linkId = sanitize_text_field(wp_unslash((string) $_GET['stj_sandbox_checkout']));
        $link = SandboxProvider::link($linkId);
        if (!$link) {
            Layout::send('Sandbox checkout', '<h1>Unknown sandbox link</h1>', 404);
        }

        $banner = '<div class="banner">SANDBOX CHECKOUT – local test only, no card details and no real money.</div>';
        $amount = esc_html(Money::format((int) $link['amount_pence']));
        $currency = esc_html((string) $link['currency']);
        $summary = '<dl><div class="row"><dt>Item</dt><dd>' . esc_html((string) $link['description']) . '</dd></div>'
            . "<div class=\"row amount\"><dt>Total</dt><dd>{$amount} {$currency}</dd></div></dl>";

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $payment = SandboxProvider::pay($linkId);
            if (!$payment) {
                Layout::send('Sandbox checkout', "{$banner}<h1>This link is no longer active</h1>{$summary}<p class=\"status\">No payment was taken.</p>", 410);
            }
            $request = $this->service->findByProviderLink('sandbox', $linkId);
            if ($request) {
                $this->service->recordPayment($request, $payment, 'sandbox_checkout', 'sbx_evt_' . $payment->reference);
            }
            $back = $request ? '<p><a class="button" href="' . esc_url(add_query_arg('done', '1', $request->payPageUrl())) . '">Back to the club website</a></p>' : '';
            Layout::send('Sandbox checkout', "{$banner}<h1>Payment successful</h1>{$summary}<p class=\"status\">Sandbox payment reference: " . esc_html($payment->reference) . "</p>{$back}");
        }

        if (!$link['active'] || SandboxProvider::isPaid($linkId)) {
            Layout::send('Sandbox checkout', "{$banner}<h1>This link is no longer active</h1>{$summary}", 410);
        }

        $action = esc_url(add_query_arg('stj_sandbox_checkout', $linkId, home_url('/')));
        Layout::send('Sandbox checkout', "{$banner}<h1>Checkout</h1>{$summary}<form method=\"post\" action=\"{$action}\"><button class=\"button\" type=\"submit\">Pay {$amount} (sandbox)</button></form>");
    }
}
