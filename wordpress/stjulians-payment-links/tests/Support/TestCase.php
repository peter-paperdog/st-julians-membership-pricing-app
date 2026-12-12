<?php

namespace StJulians\PaymentLinks\Tests\Support;

use StJulians\PaymentLinks\PaymentRequestService;
use StJulians\PaymentLinks\Repository;
use StJulians\PaymentLinks\Schema;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected FakeProvider $provider;
    protected PaymentRequestService $service;
    protected int $staff;
    protected int $subscriber;
    /** @var array<int, array<string, mixed>> Every wp_mail call in the test (nothing is sent). */
    protected array $mails = [];
    /** @var callable */
    private $mailCapture;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->query('DELETE FROM ' . Schema::requestsTable());
        $wpdb->query('DELETE FROM ' . Schema::eventsTable());
        $wpdb->query('DELETE FROM ' . Schema::refundsTable());
        $this->provider = new FakeProvider();
        $this->service = new PaymentRequestService(new Repository(), $this->provider);
        $this->staff = self::user('test-staff', 'editor', true);
        $this->subscriber = self::user('test-subscriber', 'subscriber', false);
        wp_set_current_user(0);

        $this->mails = [];
        $this->mailCapture = function ($null, $atts) {
            $this->mails[] = $atts;
            return true;
        };
        add_filter('pre_wp_mail', $this->mailCapture, 10, 2);
    }

    protected function tearDown(): void
    {
        remove_filter('pre_wp_mail', $this->mailCapture, 10);
        parent::tearDown();
    }

    /** @return array<int, array<string, mixed>> Mails whose subject contains $needle. */
    protected function mailsAbout(string $needle): array
    {
        return array_values(array_filter($this->mails, static fn ($m) => str_contains((string) $m['subject'], $needle)));
    }

    protected static function user(string $login, string $role, bool $canManage): int
    {
        $user = get_user_by('login', $login);
        $id = $user ? $user->ID : wp_insert_user([
            'user_login' => $login,
            'user_pass' => wp_generate_password(24),
            'user_email' => $login . '@example.test',
            'role' => $role,
        ]);
        $u = new \WP_User($id);
        foreach (['stj_view_payment_links', 'stj_manage_payment_links'] as $cap) {
            $canManage ? $u->add_cap($cap) : $u->remove_cap($cap);
        }
        return (int) $id;
    }

    /** @return array<string, mixed> */
    protected static function form(array $overrides = []): array
    {
        return $overrides + [
            'request_type' => 'membership_renewal',
            'member_name' => 'Jane Member',
            'member_reference' => 'M-1042',
            'amount' => '925.00',
            'email' => 'member@example.test',
            'secretary_approved' => false,
            'idempotency_key' => wp_generate_uuid4(),
        ];
    }
}
