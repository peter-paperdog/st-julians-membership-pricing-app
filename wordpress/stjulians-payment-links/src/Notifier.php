<?php

namespace StJulians\PaymentLinks;

/**
 * Sends the plugin's emails through wp_mail (the site's mailer, e.g. WP Mail SMTP).
 *
 * Never throws: a mail problem must not stop a payment from being recorded. Callers record
 * the outcome as an audit event, without the addresses.
 */
class Notifier
{
    /**
     * Staff who hear about payments and problems: whoever created the request (while they can still
     * see payment links) plus the addresses in STJ_PAYLINKS_NOTIFY_EMAILS (comma-separated).
     *
     * @return string[]
     */
    public function staffRecipients(PaymentRequest $r): array
    {
        $to = self::configuredRecipients();
        $creator = get_userdata($r->created_by);
        if ($creator && $creator->user_email && user_can($creator, CAP_VIEW)) {
            $to[] = strtolower($creator->user_email);
        }
        return array_values(array_unique($to));
    }

    /** @return string[] */
    public static function configuredRecipients(): array
    {
        if (!defined('STJ_PAYLINKS_NOTIFY_EMAILS')) {
            return [];
        }
        $list = array_map('trim', explode(',', (string) STJ_PAYLINKS_NOTIFY_EMAILS));
        return array_values(array_unique(array_map('strtolower', array_filter($list, static fn ($e) => $e !== '' && is_email($e)))));
    }

    /** Whether members get an email receipt when they pay (STJ_PAYLINKS_MEMBER_RECEIPTS, default on). */
    public static function memberReceiptsEnabled(): bool
    {
        return !defined('STJ_PAYLINKS_MEMBER_RECEIPTS') || (bool) STJ_PAYLINKS_MEMBER_RECEIPTS;
    }

    /**
     * @param string|string[] $to
     * @param array{subject: string, text: string, html: string} $mail
     */
    public function send($to, array $mail): bool
    {
        if ($to === [] || $to === '') {
            return false;
        }
        $setAltBody = static function ($phpmailer) use ($mail): void {
            $phpmailer->AltBody = $mail['text'];
        };
        add_action('phpmailer_init', $setAltBody);
        try {
            return (bool) wp_mail($to, $mail['subject'], $mail['html'], ['Content-Type: text/html; charset=UTF-8']);
        } catch (\Throwable $e) {
            return false;
        } finally {
            remove_action('phpmailer_init', $setAltBody);
        }
    }
}
