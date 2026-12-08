<?php

namespace StJulians\PaymentLinks;

/**
 * The payment request email in British English, as plain text (for "Copy email") and HTML (for sending).
 */
final class EmailTemplate
{
    /** @return array{subject: string, text: string, html: string} */
    public static function build(PaymentRequest $r): array
    {
        $club = Plugin::clubName();
        $purpose = RequestType::purpose($r->request_type);
        $refLabel = RequestType::referenceLabel($r->request_type);
        $amount = Money::format($r->amount_pence);
        $url = $r->payPageUrl();
        $until = $r->expires_at ? 'The link is valid until ' . \StJulians\PaymentLinks\PublicPage\PayPage::date($r->expires_at) . '.' : '';

        $subject = sprintf('%s – payment request for your %s (%s)', $club, $purpose, $r->public_id);

        $text = implode("\n", [
            'Dear Member,',
            '',
            sprintf('Please use the secure link below to pay your %s of %s.', $purpose, $amount),
            '',
            sprintf('%s: %s', $refLabel, $r->member_reference),
            sprintf('Payment request: %s', $r->public_id),
            sprintf('Amount: %s (GBP)', $amount),
            '',
            'Pay securely: ' . $url,
            '',
            ...($until !== '' ? [$until, ''] : []),
            'The link opens a page on the club website, which takes you to our payment provider\'s secure checkout. It can be used for one payment only, and the club never sees your card details.',
            '',
            'If you have any questions, please reply to this email.',
            '',
            'Kind regards,',
            $club,
        ]);

        $e = static fn (string $s): string => esc_html($s);
        $html = '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><title>' . $e($subject) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f5f4;font-family:Montserrat,Helvetica,Arial,sans-serif;color:#204232;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f4;"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;">'
            . '<tr><td style="background:#668077;color:#ffffff;padding:22px 28px;font-family:\'EB Garamond\',Georgia,serif;font-size:24px;">' . $e($club) . '</td></tr>'
            . '<tr><td style="padding:28px;font-size:15px;line-height:1.6;">'
            . '<p style="margin:0 0 16px;">Dear Member,</p>'
            . '<p style="margin:0 0 20px;">Please use the secure link below to pay your ' . $e($purpose) . ' of <strong>' . $e($amount) . '</strong>.</p>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border-top:1px solid #d5dcd9;">'
            . self::row($refLabel, $r->member_reference)
            . self::row('Payment request', $r->public_id)
            . self::row('Amount', $amount . ' (GBP)')
            . '</table>'
            . '<p style="margin:0 0 24px;"><a href="' . esc_url($url) . '" style="display:inline-block;background:#204232;color:#ffffff;text-decoration:none;padding:13px 22px;font-weight:600;">Pay ' . $e($amount) . ' securely</a></p>'
            . ($until !== '' ? '<p style="margin:0 0 16px;"><strong>' . $e($until) . '</strong></p>' : '')
            . '<p style="margin:0 0 16px;font-size:13px;color:#4d5f57;">If the button does not work, copy this address into your browser:<br><a href="' . esc_url($url) . '" style="color:#204232;word-break:break-all;">' . $e($url) . '</a></p>'
            . '<p style="margin:0 0 16px;font-size:13px;color:#4d5f57;">The link opens a page on the club website, which takes you to our payment provider\'s secure checkout. It can be used for one payment only, and the club never sees your card details.</p>'
            . '<p style="margin:0 0 16px;">If you have any questions, please reply to this email.</p>'
            . '<p style="margin:0;">Kind regards,<br>' . $e($club) . '</p>'
            . '</td></tr></table></td></tr></table></body></html>';

        return ['subject' => $subject, 'text' => $text, 'html' => $html];
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><td style="padding:10px 0;border-bottom:1px solid #d5dcd9;">' . esc_html($label) . '</td>'
            . '<td align="right" style="padding:10px 0;border-bottom:1px solid #d5dcd9;font-weight:600;">' . esc_html($value) . '</td></tr>';
    }
}
