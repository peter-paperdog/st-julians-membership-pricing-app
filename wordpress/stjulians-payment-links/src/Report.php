<?php

namespace StJulians\PaymentLinks;

/**
 * Money in and out over a period, for the staff report and the accounts (CSV).
 *
 * Cash basis: a payment counts on the day it was paid, a refund on the day it was made (for refunds made in
 * the provider's dashboard: the day the plugin found it). Days are UK days (Europe/London), both ends included.
 * Test and live payments are never mixed: every report is for one provider mode.
 */
final class Report
{
    /** The longest period one report may cover. */
    public const MAX_DAYS = 1100;

    public function __construct(private Repository $repo)
    {
    }

    /**
     * @return array{0: string, 1: string} UTC MySQL datetimes [from, to) for the UK days $from..$to.
     */
    public static function utcRange(string $from, string $to): array
    {
        $tz = new \DateTimeZone('Europe/London');
        $start = self::day($from, $tz);
        $end = self::day($to, $tz);
        if ($start === null || $end === null) {
            throw new ServiceException('invalid_range', 'Choose a start and end date.', 400);
        }
        if ($end < $start) {
            throw new ServiceException('invalid_range', 'The end date is before the start date.', 400);
        }
        if ($start->diff($end)->days > self::MAX_DAYS) {
            throw new ServiceException('invalid_range', 'Choose a period of three years or less.', 400);
        }
        $utc = new \DateTimeZone('UTC');
        return [
            $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            $end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    public static function validMode(string $mode): bool
    {
        return $mode === 'live' || $mode === 'test';
    }

    /**
     * Totals per request type (in RequestType order), the overall totals and what is still unpaid now.
     *
     * @return array<string, mixed>
     */
    public function summary(string $from, string $to, string $mode): array
    {
        [$a, $b] = self::utcRange($from, $to);
        $rows = [];
        foreach (RequestType::all() as $t) {
            $rows[$t['id']] = ['request_type' => $t['id'], 'label' => $t['label'], 'payments' => 0, 'received_pence' => 0, 'refunds' => 0, 'refunded_pence' => 0];
        }
        foreach ($this->repo->paidBetween($a, $b, $mode) as $p) {
            if (!isset($rows[(string) $p->request_type])) {
                continue;
            }
            $row = &$rows[(string) $p->request_type];
            $row['payments']++;
            $row['received_pence'] += (int) $p->amount_pence;
            unset($row);
        }
        foreach ($this->repo->refundsBetween($a, $b, $mode) as $f) {
            if (!isset($rows[(string) $f->request_type])) {
                continue;
            }
            $row = &$rows[(string) $f->request_type];
            $row['refunds']++;
            $row['refunded_pence'] += (int) $f->amount_pence;
            unset($row);
        }

        $outstanding = $this->repo->outstanding($mode);
        $total = ['payments' => 0, 'received_pence' => 0, 'refunds' => 0, 'refunded_pence' => 0, 'net_pence' => 0, 'outstanding' => 0, 'outstanding_pence' => 0];
        foreach ($rows as $type => &$row) {
            $row['net_pence'] = $row['received_pence'] - $row['refunded_pence'];
            $row['outstanding'] = $outstanding[$type]['count'] ?? 0;
            $row['outstanding_pence'] = $outstanding[$type]['pence'] ?? 0;
            foreach ($total as $k => $_) {
                $total[$k] += $row[$k];
            }
        }
        unset($row);

        return ['from' => $from, 'to' => $to, 'mode' => $mode, 'rows' => array_values($rows), 'total' => $total];
    }

    /**
     * One row per payment and per refund in the period, oldest first. No member email addresses.
     *
     * @return array<int, array<string, string|int>>
     */
    public function transactions(string $from, string $to, string $mode): array
    {
        [$a, $b] = self::utcRange($from, $to);
        $out = [];
        foreach ($this->repo->paidBetween($a, $b, $mode) as $p) {
            $r = PaymentRequest::fromRow($p);
            $out[] = [
                'at' => (string) $r->paid_at,
                'kind' => 'Payment',
                'request_id' => $r->id,
                'public_id' => $r->public_id,
                'type' => RequestType::label($r->request_type),
                'name' => $r->member_name,
                'reference' => $r->member_reference,
                'amount_pence' => $r->amount_pence,
                'currency' => $r->currency,
                'status' => $r->refunded_pence >= $r->amount_pence ? 'Refunded' : ($r->refunded_pence > 0 ? 'Part refunded' : 'Paid'),
                'provider_ref' => (string) $r->provider_payment_ref,
                'staff' => self::userName($r->created_by),
                'note' => '',
            ];
        }
        foreach ($this->repo->refundsBetween($a, $b, $mode) as $f) {
            $reason = PaymentRequestService::REFUND_REASONS[(string) $f->reason] ?? (string) $f->reason;
            $out[] = [
                'at' => (string) $f->created_at,
                'kind' => 'Refund',
                'request_id' => (int) $f->request_id,
                'public_id' => (string) $f->public_id,
                'type' => RequestType::label((string) $f->request_type),
                'name' => (string) ($f->member_name ?? ''),
                'reference' => (string) $f->member_reference,
                'amount_pence' => -(int) $f->amount_pence,
                'currency' => (string) $f->currency,
                'status' => $f->status === 'pending' ? 'Refund pending' : 'Refunded',
                'provider_ref' => (string) ($f->provider_refund_id ?: $f->provider_payment_ref),
                'staff' => $f->created_by ? self::userName((int) $f->created_by) : '',
                'note' => trim($reason . ($f->note ? ': ' . $f->note : '')),
            ];
        }
        usort($out, static fn ($x, $y) => [$x['at'], $x['kind']] <=> [$y['at'], $y['kind']]);
        return $out;
    }

    /**
     * The transactions as CSV for Excel and accounting software: UTF-8 with BOM, CRLF line ends, UK local
     * times, amounts as plain numbers (refunds negative). Text cells that a spreadsheet would run as a
     * formula are prefixed with an apostrophe.
     *
     * @param array<int, array<string, string|int>> $rows
     */
    public static function csv(array $rows, string $mode): string
    {
        $lines = [['Date', 'Time', 'Type', 'Payment request', 'Payment for', 'Name', 'Reference', 'Amount', 'Currency', 'Status', 'Provider reference', 'Mode', 'Staff', 'Note']];
        $tz = new \DateTimeZone('Europe/London');
        foreach ($rows as $r) {
            $when = (new \DateTimeImmutable((string) $r['at'], new \DateTimeZone('UTC')))->setTimezone($tz);
            $lines[] = [
                $when->format('Y-m-d'),
                $when->format('H:i'),
                self::text((string) $r['kind']),
                self::text((string) $r['public_id']),
                self::text((string) $r['type']),
                self::text((string) ($r['name'] ?? '')),
                self::text((string) $r['reference']),
                number_format(((int) $r['amount_pence']) / 100, 2, '.', ''),
                self::text((string) $r['currency']),
                self::text((string) $r['status']),
                self::text((string) $r['provider_ref']),
                $mode === 'live' ? 'Live' : 'Test',
                self::text((string) $r['staff']),
                self::text((string) $r['note']),
            ];
        }
        $out = "\xEF\xBB\xBF";
        foreach ($lines as $cells) {
            $out .= implode(',', array_map([self::class, 'quote'], $cells)) . "\r\n";
        }
        return $out;
    }

    public static function filename(string $from, string $to, string $mode): string
    {
        return sprintf('stjulians-payments-%s-to-%s%s.csv', $from, $to, $mode === 'live' ? '' : '-TEST');
    }

    private static function day(string $ymd, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, $tz);
        return $d && $d->format('Y-m-d') === $ymd ? $d : null;
    }

    /** Neutralises spreadsheet formulas (CSV injection) in free text. */
    private static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r", "\n"], ' ', $s);
        return $s !== '' && strpbrk($s[0], "=+-@\t") !== false ? "'" . $s : $s;
    }

    private static function quote(string $cell): string
    {
        return preg_match('/[",\s]/', $cell) ? '"' . str_replace('"', '""', $cell) . '"' : $cell;
    }

    private static function userName(int $id): string
    {
        $u = get_userdata($id);
        return $u ? $u->display_name : '';
    }
}
