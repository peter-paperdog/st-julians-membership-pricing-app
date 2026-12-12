<?php

namespace StJulians\PaymentLinks;

use StJulians\PaymentLinks\PublicPage\PayPage;

/**
 * Emails in British English, each as plain text (for "Copy email" and the text part) and HTML.
 *
 * Member emails: the payment request, the reminder and the receipt. Staff emails: payment received
 * and alerts that need someone to look at the request. Staff emails never contain the member's email.
 */
final class EmailTemplate
{
    /** @return array{subject: string, text: string, html: string} */
    public static function build(PaymentRequest $r): array
    {
        $club = Plugin::clubName();
        $purpose = RequestType::purpose($r->request_type);
        $amount = Money::format($r->amount_pence);
        $until = self::validUntil($r);

        return self::member(
            $r->member_name,
            sprintf('%s – payment request for your %s (%s)', $club, $purpose, $r->public_id),
            [sprintf('Please use the secure link below to pay your %s of %s.', $purpose, $amount)],
            self::requestRows($r),
            $r,
            $until !== '' ? [$until] : [],
            ['The link opens a page on the club website, which takes you to our payment provider\'s secure checkout. It can be used for one payment only, and the club never sees your card details.'],
            ['If you have any questions, please reply to this email.']
        );
    }

    /** @return array{subject: string, text: string, html: string} */
    public static function reminder(PaymentRequest $r): array
    {
        $club = Plugin::clubName();
        $purpose = RequestType::purpose($r->request_type);
        $until = self::validUntil($r);

        return self::member(
            $r->member_name,
            sprintf('%s – reminder: payment for your %s (%s)', $club, $purpose, $r->public_id),
            [sprintf('This is a friendly reminder that your %s of %s has not been paid yet.', $purpose, Money::format($r->amount_pence))],
            self::requestRows($r),
            $r,
            $until !== '' ? [$until] : [],
            [],
            [
                'If you have already paid, thank you, and please ignore this email.',
                'If you have any questions, please reply to this email.',
            ]
        );
    }

    /** @return array{subject: string, text: string, html: string} */
    public static function receipt(PaymentRequest $r): array
    {
        $club = Plugin::clubName();
        $purpose = RequestType::purpose($r->request_type);
        $rows = self::requestRows($r);
        if ($r->paid_at) {
            $rows['Paid on'] = PayPage::date($r->paid_at);
        }

        return self::member(
            $r->member_name,
            sprintf('%s – payment received for your %s (%s)', $club, $purpose, $r->public_id),
            [sprintf('Thank you. We have received your payment of %s for your %s.', Money::format($r->amount_pence), $purpose)],
            $rows,
            null,
            [],
            [],
            [
                'Please keep this email for your records.',
                'If you have any questions, please reply to this email.',
            ]
        );
    }

    /**
     * To staff when a request is paid ('paid', or 'paid_after_cancel' which needs a decision).
     *
     * @return array{subject: string, text: string, html: string}
     */
    public static function staffPaid(PaymentRequest $r, string $event): array
    {
        $late = $event === 'paid_after_cancel';
        $lead = $late
            ? ['This request had already been cancelled or had expired, but the member paid it anyway. Decide whether to keep the payment or refund it.']
            : ['A payment request has been paid.'];

        return self::staff($r, ($late ? 'Paid after cancellation' : 'Paid') . ': ', $lead, [
            'Paid on' => $r->paid_at ? PayPage::date($r->paid_at) : '–',
            'Payment reference' => (string) $r->provider_payment_ref,
        ]);
    }

    /**
     * To staff when something about a request needs checking.
     *
     * @param array<string, mixed> $details The event details.
     * @return array{subject: string, text: string, html: string}|null Null for events that need no alert.
     */
    public static function staffAlert(PaymentRequest $r, string $event, array $details): ?array
    {
        $amount = isset($details['amount_pence']) ? Money::format((int) $details['amount_pence']) : '';
        switch ($event) {
            case 'payment_mismatch':
                return self::staff($r, 'Check payment: ', [
                    sprintf('A payment of %s %s was received for this request, which is for %s. It has NOT been marked as paid. Check it in the payment provider\'s dashboard and refund it if necessary.', $amount, strtoupper((string) ($details['currency'] ?? '')), Money::format($r->amount_pence)),
                ], ['Payment reference' => (string) ($details['payment_ref'] ?? '')]);
            case 'duplicate_payment':
                return self::staff($r, 'Second payment: ', [
                    sprintf('This request was already paid, and a second payment of %s was received. One of them should be refunded.', $amount),
                ], ['Second payment reference' => (string) ($details['payment_ref'] ?? '')]);
            case 'refund_found':
                return self::staff($r, 'Refund made in the dashboard: ', [
                    sprintf('A refund of %s was made in the payment provider\'s dashboard, not on the staff screen. It is now included in the request\'s refunds.', $amount),
                ], ['Refund reference' => (string) ($details['refund_id'] ?? '')]);
        }
        return null;
    }

    /**
     * @param string[] $intro
     * @param array<string, string> $rows
     * @param string[] $afterButton Shown in bold under the button.
     * @param string[] $notes Small print, after the fallback address.
     * @param string[] $outro
     * @return array{subject: string, text: string, html: string}
     */
    private static function member(string $name, string $subject, array $intro, array $rows, ?PaymentRequest $link, array $afterButton, array $notes, array $outro): array
    {
        $club = Plugin::clubName();
        $url = $link ? $link->payPageUrl() : null;
        $amount = $link ? Money::format($link->amount_pence) : '';

        $greeting = 'Dear ' . ($name !== '' ? $name : 'Member') . ',';
        $text = [$greeting, ''];
        foreach ($intro as $p) {
            $text[] = $p;
            $text[] = '';
        }
        foreach ($rows as $label => $value) {
            $text[] = $label . ': ' . $value;
        }
        $text[] = '';
        if ($url !== null) {
            $text[] = 'Pay securely: ' . $url;
            $text[] = '';
        }
        foreach ([...$afterButton, ...$notes, ...$outro] as $p) {
            $text[] = $p;
            $text[] = '';
        }
        $text[] = 'Kind regards,';
        $text[] = $club;

        $e = static fn (string $s): string => esc_html($s);
        $body = '<p style="margin:0 0 16px;">' . $e($greeting) . '</p>';
        foreach ($intro as $p) {
            $body .= '<p style="margin:0 0 20px;">' . self::boldAmount($e($p), $e($link ? $amount : '')) . '</p>';
        }
        $body .= self::rowsHtml($rows);
        if ($url !== null) {
            $body .= '<p style="margin:0 0 24px;"><a href="' . esc_url($url) . '" style="display:inline-block;background:#204232;color:#ffffff;text-decoration:none;padding:13px 22px;font-weight:600;">Pay ' . $e($amount) . ' securely</a></p>';
        }
        foreach ($afterButton as $p) {
            $body .= '<p style="margin:0 0 16px;"><strong>' . $e($p) . '</strong></p>';
        }
        if ($url !== null) {
            $body .= '<p style="margin:0 0 16px;font-size:13px;color:#4d5f57;">If the button does not work, copy this address into your browser:<br><a href="' . esc_url($url) . '" style="color:#204232;word-break:break-all;">' . $e($url) . '</a></p>';
        }
        foreach ($notes as $p) {
            $body .= '<p style="margin:0 0 16px;font-size:13px;color:#4d5f57;">' . $e($p) . '</p>';
        }
        foreach ($outro as $p) {
            $body .= '<p style="margin:0 0 16px;">' . $e($p) . '</p>';
        }
        $body .= '<p style="margin:0;">Kind regards,<br>' . $e($club) . '</p>';

        return ['subject' => $subject, 'text' => implode("\n", $text), 'html' => self::layout($subject, $club, $body)];
    }

    /**
     * @param string[] $lead
     * @param array<string, string> $extraRows
     * @return array{subject: string, text: string, html: string}
     */
    private static function staff(PaymentRequest $r, string $subjectPrefix, array $lead, array $extraRows): array
    {
        $subject = sprintf('[Payment links] %s%s %s – %s (%s)', $subjectPrefix, RequestType::label($r->request_type), $r->displayName(), Money::format($r->amount_pence), $r->public_id);
        $creator = get_userdata($r->created_by);
        $rows = array_filter([
            'Type' => RequestType::label($r->request_type),
            'Name' => $r->member_name,
            RequestType::referenceLabel($r->request_type) => $r->member_reference,
        ], static fn ($v) => $v !== '') + [
            'Payment request' => $r->public_id,
            'Amount' => Money::format($r->amount_pence),
        ] + array_filter($extraRows, static fn ($v) => $v !== '') + [
            'Created by' => $creator ? $creator->display_name : '–',
        ];
        if ($r->provider_mode !== 'live') {
            $rows['Mode'] = 'Test – no real money';
        }
        $url = admin_url('admin.php?page=stj-payment-links#/request/' . $r->id);

        $text = [...$lead, ''];
        foreach ($rows as $label => $value) {
            $text[] = $label . ': ' . $value;
        }
        $text[] = '';
        $text[] = 'Open the request: ' . $url;

        $e = static fn (string $s): string => esc_html($s);
        $body = '';
        foreach ($lead as $p) {
            $body .= '<p style="margin:0 0 20px;">' . $e($p) . '</p>';
        }
        $body .= self::rowsHtml($rows)
            . '<p style="margin:0;"><a href="' . esc_url($url) . '" style="display:inline-block;background:#204232;color:#ffffff;text-decoration:none;padding:11px 18px;font-weight:600;">Open the request</a></p>';

        return ['subject' => $subject, 'text' => implode("\n", $text), 'html' => self::layout($subject, Plugin::clubName() . ' · Payment links', $body)];
    }

    /** @return array<string, string> */
    private static function requestRows(PaymentRequest $r): array
    {
        return array_filter([
            'Name' => $r->member_name,
            RequestType::referenceLabel($r->request_type) => $r->member_reference,
        ], static fn ($v) => $v !== '') + [
            'Payment request' => $r->public_id,
            'Amount' => Money::format($r->amount_pence) . ' (GBP)',
        ];
    }

    private static function validUntil(PaymentRequest $r): string
    {
        return $r->expires_at ? 'The link is valid until ' . PayPage::date($r->expires_at) . '.' : '';
    }

    private static function boldAmount(string $escapedText, string $escapedAmount): string
    {
        if ($escapedAmount === '') {
            return $escapedText;
        }
        $pos = strpos($escapedText, $escapedAmount);
        return $pos === false ? $escapedText : substr_replace($escapedText, '<strong>' . $escapedAmount . '</strong>', $pos, strlen($escapedAmount));
    }

    /** @param array<string, string> $rows */
    private static function rowsHtml(array $rows): string
    {
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border-top:1px solid #d5dcd9;">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="padding:10px 0;border-bottom:1px solid #d5dcd9;">' . esc_html((string) $label) . '</td>'
                . '<td align="right" style="padding:10px 0;border-bottom:1px solid #d5dcd9;font-weight:600;">' . esc_html($value) . '</td></tr>';
        }
        return $html . '</table>';
    }

    private static function layout(string $subject, string $heading, string $body): string
    {
        return '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><title>' . esc_html($subject) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f5f4;font-family:Montserrat,Helvetica,Arial,sans-serif;color:#204232;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f4;"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;">'
            . '<tr><td style="background:#668077;color:#ffffff;padding:22px 28px;font-family:\'EB Garamond\',Georgia,serif;font-size:24px;">' . esc_html($heading) . '</td></tr>'
            . '<tr><td style="padding:28px;font-size:15px;line-height:1.6;">' . $body . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }
}
