<?php

namespace StJulians\PaymentLinks\Provider;

use StJulians\PaymentLinks\PaymentRequest;

/**
 * A payment provider that can create, deactivate and check a single-use, fixed-amount payment link.
 * All calls run on the server; secrets never reach the browser.
 */
interface Provider
{
    /** Short id stored with each request, e.g. "stripe". */
    public function id(): string;

    public function label(): string;

    /** "test" or "live". */
    public function mode(): string;

    /**
     * Creates the link. Must be idempotent for the same request attempt
     * (use $request->providerIdempotencyKey()).
     *
     * @throws ProviderException
     */
    public function createLink(PaymentRequest $request): LinkResult;

    /** @throws ProviderException */
    public function deactivateLink(PaymentRequest $request): void;

    /**
     * Asks the provider whether the link has been paid.
     *
     * @throws ProviderException
     */
    public function fetchPayment(PaymentRequest $request): ?PaymentResult;

    /** Whether repeating an unconfirmed attempt is still guaranteed not to create a second link. */
    public function canSafelyRepeat(PaymentRequest $request): bool;

    /**
     * Refunds part or all of the request's payment. Must be idempotent for the same key.
     *
     * @param string $reason One of Refunds::REASONS.
     * @throws ProviderException
     */
    public function refund(PaymentRequest $request, int $amountPence, string $reason, string $idempotencyKey): RefundResult;

    /**
     * Every refund the provider holds for the request's payment, including ones made in its dashboard.
     *
     * @return RefundResult[]
     * @throws ProviderException
     */
    public function fetchRefunds(PaymentRequest $request): array;
}
