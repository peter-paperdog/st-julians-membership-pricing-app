<?php

namespace StJulians\PaymentLinks\Tests\Support;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Provider\LinkResult;
use StJulians\PaymentLinks\Provider\PaymentResult;
use StJulians\PaymentLinks\Provider\Provider;
use StJulians\PaymentLinks\Provider\ProviderException;

/**
 * Behaves like an idempotent provider: the same idempotency key returns the same link.
 * Failures can be queued to simulate timeouts and rejections.
 */
final class FakeProvider implements Provider
{
    /** @var array<string, LinkResult> */
    public array $linksByKey = [];
    /** @var array<string, bool> link id => active */
    public array $active = [];
    /** @var array<string, PaymentResult> */
    public array $payments = [];
    /** @var string[] */
    public array $createCalls = [];
    /** @var string[] */
    public array $deactivateCalls = [];
    /** @var array<int, array{0: string, 1: bool, 2: bool}> queued [message, definitive, linkCreatedAnyway] */
    public array $failNextCreate = [];
    public bool $failDeactivate = false;
    public bool $failFetch = false;
    public bool $safeToRepeat = true;

    public function id(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Fake';
    }

    public function mode(): string
    {
        return 'test';
    }

    public function createLink(PaymentRequest $request): LinkResult
    {
        $key = $request->providerIdempotencyKey('link');
        $this->createCalls[] = $key;
        if ($this->failNextCreate) {
            [$message, $definitive, $createdAnyway] = array_shift($this->failNextCreate);
            if ($createdAnyway) {
                $this->remember($key, $request);
            }
            throw new ProviderException($message, $definitive);
        }
        return $this->remember($key, $request);
    }

    public function deactivateLink(PaymentRequest $request): void
    {
        $this->deactivateCalls[] = (string) $request->provider_link_id;
        if ($this->failDeactivate) {
            throw new ProviderException('Deactivation failed', false);
        }
        $this->active[(string) $request->provider_link_id] = false;
    }

    public function fetchPayment(PaymentRequest $request): ?PaymentResult
    {
        if ($this->failFetch) {
            throw new ProviderException('Provider unreachable', false);
        }
        return $this->payments[(string) $request->provider_link_id] ?? null;
    }

    public function canSafelyRepeat(PaymentRequest $request): bool
    {
        return $this->safeToRepeat;
    }

    /** Simulates the member paying (what the provider would record). */
    public function pay(string $linkId, int $amountPence, string $currency = 'GBP'): PaymentResult
    {
        return $this->payments[$linkId] = new PaymentResult('pi_' . substr(md5($linkId . count($this->payments)), 0, 12), $amountPence, $currency, time());
    }

    private function remember(string $key, PaymentRequest $request): LinkResult
    {
        if (!isset($this->linksByKey[$key])) {
            $id = 'plink_' . substr(md5($key), 0, 12);
            $this->linksByKey[$key] = new LinkResult($id, 'https://pay.example.test/' . $id);
            $this->active[$id] = true;
        }
        return $this->linksByKey[$key];
    }
}
