<?php

namespace StJulians\PaymentLinks\Provider;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Plugin;

/**
 * Stripe Payment Links: one Price and one Payment Link per request, limited to one completed payment.
 *
 * @see https://docs.stripe.com/api/payment_links/payment_links/create
 * @see https://docs.stripe.com/payment-links/customize#limit-the-number-of-times-a-payment-link-can-be-paid
 */
final class StripeProvider implements Provider
{
    private const API = 'https://api.stripe.com/v1';

    /** Stripe keeps idempotency keys for at least 24 hours; stay well inside that. */
    private const SAFE_REPEAT_SECONDS = 20 * HOUR_IN_SECONDS;

    /** @var callable(string, string, array<string, mixed>, array<string, string>): array{status: int, body: string} */
    private $transport;

    /**
     * @param callable|null $transport fn(method, url, params, headers) → ['status' => int, 'body' => string].
     *                                 Throws ProviderException(definitive: false) on network errors.
     */
    public function __construct(private string $secretKey, ?callable $transport = null)
    {
        $this->transport = $transport ?? [self::class, 'wpTransport'];
    }

    public function id(): string
    {
        return 'stripe';
    }

    public function label(): string
    {
        return 'Stripe';
    }

    public function mode(): string
    {
        return self::keyMode($this->secretKey);
    }

    public static function keyMode(string $key): string
    {
        return preg_match('/^(sk|rk)_live_/', $key) ? 'live' : 'test';
    }

    public function createLink(PaymentRequest $request): LinkResult
    {
        $metadata = [
            'stj_request_id' => $request->public_id,
            'stj_request_type' => $request->request_type,
            'stj_reference' => $request->member_reference,
            'stj_member_name' => $request->member_name,
        ];

        $price = $this->call('POST', '/prices', [
            'currency' => 'gbp',
            'unit_amount' => $request->amount_pence,
            'product_data' => [
                'name' => $request->description(),
                'metadata' => $metadata,
            ],
            'metadata' => $metadata,
        ], $request->providerIdempotencyKey('price'));

        $link = $this->call('POST', '/payment_links', [
            'line_items' => [['price' => $price['id'], 'quantity' => 1]],
            'restrictions' => ['completed_sessions' => ['limit' => 1]],
            'submit_type' => 'pay',
            'metadata' => $metadata,
            'payment_intent_data' => [
                'description' => $request->description(),
                'metadata' => $metadata,
            ],
            'inactive_message' => 'This payment link is no longer active. If you think this is a mistake, please contact the club office.',
            'custom_text' => ['submit' => ['message' => sprintf('Paying %s, request %s. The club never sees your card details.', Plugin::clubName(), $request->public_id)]],
            // Back to the club's own page, which confirms the payment with Stripe and says thank you.
            'after_completion' => ['type' => 'redirect', 'redirect' => ['url' => add_query_arg('done', '1', $request->payPageUrl())]],
        ], $request->providerIdempotencyKey('link'));

        if (empty($link['id']) || empty($link['url'])) {
            throw new ProviderException('Stripe returned an unexpected response.', false);
        }

        // client_reference_id lets the Checkout Session be matched to the request in the Stripe Dashboard.
        $url = $link['url'] . (str_contains($link['url'], '?') ? '&' : '?') . 'client_reference_id=' . rawurlencode($request->public_id);

        return new LinkResult((string) $link['id'], $url);
    }

    public function deactivateLink(PaymentRequest $request): void
    {
        if ($request->provider_link_id === null) {
            return;
        }
        $this->call('POST', '/payment_links/' . rawurlencode($request->provider_link_id), ['active' => 'false'], null);
    }

    public function fetchPayment(PaymentRequest $request): ?PaymentResult
    {
        if ($request->provider_link_id === null) {
            return null;
        }
        $sessions = $this->call('GET', '/checkout/sessions', [
            'payment_link' => $request->provider_link_id,
            'limit' => 10,
        ], null);
        foreach ($sessions['data'] ?? [] as $session) {
            $result = self::paymentFromSession($session);
            if ($result) {
                return $result;
            }
        }
        return null;
    }

    public function canSafelyRepeat(PaymentRequest $request): bool
    {
        return time() - (int) strtotime($request->updated_at . ' UTC') < self::SAFE_REPEAT_SECONDS
            && time() - (int) strtotime($request->created_at . ' UTC') < self::SAFE_REPEAT_SECONDS;
    }

    /** @see https://docs.stripe.com/api/refunds/create */
    public function refund(PaymentRequest $request, int $amountPence, string $reason, string $idempotencyKey): RefundResult
    {
        $intent = self::paymentIntentId($request);
        $params = [
            'payment_intent' => $intent,
            'amount' => $amountPence,
            'metadata' => ['stj_request_id' => $request->public_id, 'stj_refund_key' => $idempotencyKey],
        ];
        if (in_array($reason, ['requested_by_customer', 'duplicate'], true)) {
            $params['reason'] = $reason;
        }
        return self::refundFrom($this->call('POST', '/refunds', $params, $idempotencyKey));
    }

    /** @see https://docs.stripe.com/api/refunds/list */
    public function fetchRefunds(PaymentRequest $request): array
    {
        $list = $this->call('GET', '/refunds', ['payment_intent' => self::paymentIntentId($request), 'limit' => 100], null);
        return array_map([self::class, 'refundFrom'], array_values(array_filter($list['data'] ?? [], 'is_array')));
    }

    /** @param array<string, mixed> $refund A Refund object. */
    public static function refundFrom(array $refund): RefundResult
    {
        if (empty($refund['id']) || !isset($refund['amount'])) {
            throw new ProviderException('Stripe returned an unexpected refund response.', false);
        }
        $status = match ((string) ($refund['status'] ?? '')) {
            'succeeded' => RefundResult::STATUS_SUCCEEDED,
            'failed', 'canceled' => RefundResult::STATUS_FAILED,
            default => RefundResult::STATUS_PENDING, // pending, requires_action
        };
        $key = $refund['metadata']['stj_refund_key'] ?? null;
        return new RefundResult((string) $refund['id'], (int) $refund['amount'], $status, is_string($key) ? $key : null);
    }

    private static function paymentIntentId(PaymentRequest $request): string
    {
        $ref = (string) $request->provider_payment_ref;
        if (!str_starts_with($ref, 'pi_')) {
            throw new ProviderException('This payment has no Stripe PaymentIntent, so it cannot be refunded from here. Refund it in the Stripe Dashboard.', true);
        }
        return $ref;
    }

    /**
     * @param array<string, mixed> $session A Checkout Session object.
     */
    public static function paymentFromSession(array $session): ?PaymentResult
    {
        if (($session['payment_status'] ?? '') !== 'paid') {
            return null;
        }
        $intent = $session['payment_intent'] ?? null;
        $reference = (string) (is_array($intent) ? ($intent['id'] ?? '') : ($intent ?? $session['id'] ?? ''));
        return new PaymentResult(
            $reference,
            (int) ($session['amount_total'] ?? -1),
            strtoupper((string) ($session['currency'] ?? '')),
            isset($session['created']) ? (int) $session['created'] : null
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $params, ?string $idempotencyKey): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->secretKey,
            'Stripe-Version' => '2024-06-20',
        ];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $response = ($this->transport)($method, self::API . $path, $params, $headers);
        $status = (int) $response['status'];
        $body = json_decode((string) $response['body'], true);

        if ($status >= 200 && $status < 300 && is_array($body)) {
            return $body;
        }

        $message = is_array($body) && isset($body['error']['message'])
            ? 'Stripe: ' . $body['error']['message']
            : 'Stripe returned HTTP ' . $status . '.';
        // 4xx (except 409 idempotency conflicts and 429 rate limits) means Stripe did not carry it out.
        $definitive = $status >= 400 && $status < 500 && !in_array($status, [409, 429], true);
        throw new ProviderException($message, $definitive);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public static function wpTransport(string $method, string $url, array $params, array $headers): array
    {
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC1738);
        $args = ['method' => $method, 'headers' => $headers, 'timeout' => 20];
        if ($method === 'GET') {
            $url .= ($query !== '' ? '?' . $query : '');
        } else {
            $args['body'] = $query;
            $args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            throw new ProviderException('Could not reach Stripe: ' . $response->get_error_message(), false);
        }
        return ['status' => (int) wp_remote_retrieve_response_code($response), 'body' => (string) wp_remote_retrieve_body($response)];
    }
}
