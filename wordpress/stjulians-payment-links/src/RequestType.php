<?php

namespace StJulians\PaymentLinks;

final class RequestType
{
    public const NEW_MEMBERSHIP = 'new_membership';
    public const MEMBERSHIP_RENEWAL = 'membership_renewal';
    public const BOOKING_DEPOSIT = 'booking_deposit';

    private const TYPES = [
        self::NEW_MEMBERSHIP => [
            'label' => 'New membership',
            'purpose' => 'new membership fee',
            'reference_label' => 'Membership reference',
            'requires_secretary_approval' => true,
        ],
        self::MEMBERSHIP_RENEWAL => [
            'label' => 'Membership renewal',
            'purpose' => 'membership renewal fee',
            'reference_label' => 'Membership reference',
            'requires_secretary_approval' => false,
        ],
        self::BOOKING_DEPOSIT => [
            'label' => 'Booking deposit',
            'purpose' => 'booking deposit',
            'reference_label' => 'Booking reference',
            'requires_secretary_approval' => false,
        ],
    ];

    public static function isValid(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function label(string $type): string
    {
        return self::TYPES[$type]['label'] ?? $type;
    }

    public static function purpose(string $type): string
    {
        return self::TYPES[$type]['purpose'] ?? $type;
    }

    public static function referenceLabel(string $type): string
    {
        return self::TYPES[$type]['reference_label'] ?? 'Reference';
    }

    public static function requiresSecretaryApproval(string $type): bool
    {
        return self::TYPES[$type]['requires_secretary_approval'] ?? false;
    }

    /** Membership fees, which staff can work out with the fee calculator. */
    public static function isMembership(string $type): bool
    {
        return $type === self::NEW_MEMBERSHIP || $type === self::MEMBERSHIP_RENEWAL;
    }

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $out = [];
        foreach (self::TYPES as $id => $t) {
            $out[] = ['id' => $id] + $t;
        }
        return $out;
    }
}
