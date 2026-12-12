<?php

namespace StJulians\PaymentLinks\Rest;

use StJulians\PaymentLinks\Dashboard;
use StJulians\PaymentLinks\EmailTemplate;
use StJulians\PaymentLinks\Money;
use StJulians\PaymentLinks\Notifier;
use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\PaymentRequestService;
use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\Provider\ProviderFactory;
use StJulians\PaymentLinks\Report;
use StJulians\PaymentLinks\RequestType;
use StJulians\PaymentLinks\ServiceException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use const StJulians\PaymentLinks\CAP_MANAGE;
use const StJulians\PaymentLinks\CAP_REFUND;
use const StJulians\PaymentLinks\CAP_VIEW;

/**
 * REST API for the staff app. Authenticated with the WordPress login cookie + X-WP-Nonce,
 * so only logged-in staff with the plugin capabilities can use it.
 */
final class RequestsController
{
    public const NS = 'stj-payment-links/v1';

    /**
     * @param PaymentRequestService|null $service Null: use the shared Plugin::service() at request time.
     */
    public function __construct(private ?PaymentRequestService $service = null)
    {
    }

    private function service(): PaymentRequestService
    {
        return $this->service ?? Plugin::service();
    }

    public function register(): void
    {
        $view = static fn (): bool => current_user_can(CAP_VIEW);
        $manage = static fn (): bool => current_user_can(CAP_MANAGE);
        $id = ['id' => ['type' => 'integer', 'required' => true]];

        register_rest_route(self::NS, '/config', [
            'methods' => 'GET', 'permission_callback' => $view, 'callback' => [$this, 'config'],
        ]);
        register_rest_route(self::NS, '/requests', [
            ['methods' => 'GET', 'permission_callback' => $view, 'callback' => [$this, 'list']],
            ['methods' => 'POST', 'permission_callback' => $manage, 'callback' => [$this, 'create']],
        ]);
        register_rest_route(self::NS, '/dashboard', [
            'methods' => 'GET', 'permission_callback' => $view, 'callback' => [$this, 'dashboard'],
        ]);
        register_rest_route(self::NS, '/reports/summary', [
            'methods' => 'GET', 'permission_callback' => $view, 'callback' => [$this, 'reportSummary'],
        ]);
        register_rest_route(self::NS, '/reports/export', [
            'methods' => 'GET', 'permission_callback' => $view, 'callback' => [$this, 'reportExport'],
        ]);
        register_rest_route(self::NS, '/requests/preview', [
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => [$this, 'preview'],
        ]);
        register_rest_route(self::NS, '/requests/(?P<id>\d+)', [
            'methods' => 'GET', 'permission_callback' => $view, 'callback' => [$this, 'get'], 'args' => $id,
        ]);
        $refund = static fn () => current_user_can(CAP_REFUND);
        register_rest_route(self::NS, '/requests/(?P<id>\d+)/refund', [
            'methods' => 'POST', 'permission_callback' => $refund, 'callback' => [$this, 'refund'], 'args' => $id,
        ]);
        foreach (['cancel' => $manage, 'retry' => $manage, 'refresh' => $view, 'send-email' => $manage] as $action => $perm) {
            register_rest_route(self::NS, '/requests/(?P<id>\d+)/' . $action, [
                'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [$this, 'action'], 'args' => $id,
            ]);
        }
    }

    public function config(): WP_REST_Response
    {
        $provider = $this->service()->provider();
        return self::noStore(new WP_REST_Response([
            'club_name' => Plugin::clubName(),
            'provider' => $provider ? ['id' => $provider->id(), 'label' => $provider->label(), 'mode' => $provider->mode()] : null,
            'provider_error' => $provider ? null : ProviderFactory::configError(),
            'request_types' => RequestType::all(),
            'min_amount_pence' => Money::MIN_PENCE,
            'max_amount_pence' => Money::maxPence(),
            'can_manage' => current_user_can(CAP_MANAGE),
            'can_send_email' => current_user_can(CAP_MANAGE),
            'can_refund' => current_user_can(CAP_REFUND),
            'refund_reasons' => PaymentRequestService::REFUND_REASONS,
            'expiry_options' => PaymentRequestService::EXPIRY_OPTIONS,
            'default_expiry_days' => PaymentRequestService::DEFAULT_EXPIRY_DAYS,
            'notifications' => [
                'extra_recipients' => count(Notifier::configuredRecipients()),
                'member_receipts' => Notifier::memberReceiptsEnabled(),
                'reminder_days_before_expiry' => PaymentRequestService::REMINDER_DAYS_BEFORE_EXPIRY,
                'reminder_days_without_expiry' => PaymentRequestService::REMINDER_DAYS_WITHOUT_EXPIRY,
            ],
        ]));
    }

    /** @return WP_REST_Response */
    public function list(WP_REST_Request $request)
    {
        $page = max(1, (int) $request->get_param('page'));
        $perPage = 25;
        $result = $this->service()->repository()->search([
            'status' => in_array($request->get_param('status'), [...PaymentRequest::OPEN_STATUSES, 'paid', 'cancelled'], true) ? (string) $request->get_param('status') : '',
            'search' => sanitize_text_field((string) $request->get_param('search')),
            'limit' => $perPage,
            'offset' => ($page - 1) * $perPage,
        ]);
        return self::noStore(new WP_REST_Response([
            'items' => array_map(static fn (PaymentRequest $r) => $r->toArray(), $result['items']),
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
        ]));
    }

    /** @return WP_REST_Response|WP_Error */
    public function dashboard()
    {
        return $this->handle(fn () => (new Dashboard($this->service()->repository()))->build($this->service()->provider()?->mode() ?? 'live'));
    }

    /** @return WP_REST_Response|WP_Error */
    public function reportSummary(WP_REST_Request $request)
    {
        return $this->handle(function () use ($request) {
            [$from, $to, $mode] = $this->reportParams($request);
            $report = new Report($this->service()->repository());
            // The on-screen list of the period's payments and refunds (no member emails, as in the CSV).
            $rows = array_map(
                // Stored as UTC without a zone: send ISO 8601, so the browser does not read it as local time.
                static fn (array $t): array => ['at' => gmdate('c', (int) strtotime($t['at'] . ' UTC'))] + $t,
                $report->transactions($from, $to, $mode)
            );
            return $report->summary($from, $to, $mode) + ['transactions' => $rows];
        });
    }

    /**
     * The CSV as JSON ({filename, csv}): the app saves it as a file. Every export is recorded in the
     * audit log, since it carries the period's payments.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function reportExport(WP_REST_Request $request)
    {
        return $this->handle(function () use ($request) {
            [$from, $to, $mode] = $this->reportParams($request);
            $rows = (new Report($this->service()->repository()))->transactions($from, $to, $mode);
            $this->service()->repository()->addEvent(null, 'report_exported', get_current_user_id(), ['from' => $from, 'to' => $to, 'mode' => $mode, 'rows' => count($rows)]);
            return ['filename' => Report::filename($from, $to, $mode), 'rows' => count($rows), 'csv' => Report::csv($rows, $mode)];
        });
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function reportParams(WP_REST_Request $request): array
    {
        $mode = (string) ($request->get_param('mode') ?? '');
        if ($mode === '') {
            $mode = $this->service()->provider()?->mode() ?? 'live';
        }
        if (!Report::validMode($mode)) {
            throw new ServiceException('invalid_mode', 'Choose live or test payments.', 400);
        }
        return [(string) $request->get_param('from'), (string) $request->get_param('to'), $mode];
    }

    /** @return WP_REST_Response|WP_Error */
    public function preview(WP_REST_Request $request)
    {
        return $this->handle(fn () => $this->service()->preview(self::input($request), get_current_user_id()));
    }

    /** @return WP_REST_Response|WP_Error */
    public function create(WP_REST_Request $request)
    {
        return $this->handle(function () use ($request) {
            $input = self::input($request);
            $input['idempotency_key'] = (string) $request->get_param('idempotency_key');
            $input['replace_request_ids'] = (array) ($request->get_param('replace_request_ids') ?? []);
            return $this->detail($this->service()->create($input, get_current_user_id()));
        });
    }

    /** @return WP_REST_Response|WP_Error */
    public function get(WP_REST_Request $request)
    {
        return $this->handle(function () use ($request) {
            $r = $this->service()->repository()->find((int) $request['id']);
            if (!$r) {
                throw new ServiceException('not_found', 'Payment request not found.', 404);
            }
            return $this->detail($r);
        });
    }

    /** @return WP_REST_Response|WP_Error */
    public function refund(WP_REST_Request $request)
    {
        return $this->handle(fn () => $this->detail($this->service()->refund((int) $request['id'], [
            'amount' => (string) $request->get_param('amount'),
            'reason' => (string) $request->get_param('reason'),
            'note' => (string) $request->get_param('note'),
            'idempotency_key' => (string) $request->get_param('idempotency_key'),
        ], get_current_user_id())));
    }

    /** @return WP_REST_Response|WP_Error */
    public function action(WP_REST_Request $request)
    {
        $id = (int) $request['id'];
        $user = get_current_user_id();
        $action = basename($request->get_route());
        return $this->handle(function () use ($action, $id, $user) {
            switch ($action) {
                case 'cancel':
                    return $this->detail($this->service()->cancel($id, $user));
                case 'retry':
                    return $this->detail($this->service()->retry($id, $user));
                case 'refresh':
                    return $this->detail($this->service()->refreshStatus($id, $user));
                default:
                    return $this->detail($this->service()->sendEmail($id, $user));
            }
        });
    }

    /** @return array<string, mixed> */
    private function detail(PaymentRequest $r): array
    {
        $data = $r->toArray();
        $data['events'] = $this->service()->repository()->events($r->id);
        $data['refunds'] = $this->service()->repository()->refunds($r->id);
        if ($r->status === PaymentRequest::STATUS_ACTIVE) {
            $mail = EmailTemplate::build($r);
            $data['email_subject'] = $mail['subject'];
            $data['email_text'] = $mail['text'];
        }
        return $data;
    }

    /** @return array<string, mixed> */
    private static function input(WP_REST_Request $request): array
    {
        return [
            'request_type' => (string) $request->get_param('request_type'),
            'member_name' => (string) $request->get_param('member_name'),
            'member_reference' => (string) $request->get_param('member_reference'),
            'amount' => (string) $request->get_param('amount'),
            'email' => (string) $request->get_param('email'),
            'secretary_approved' => $request->get_param('secretary_approved'),
            'expires_in_days' => $request->get_param('expires_in_days') ?? PaymentRequestService::DEFAULT_EXPIRY_DAYS,
            'reminder' => $request->get_param('reminder') ?? false,
            'fee_basis' => (string) $request->get_param('fee_basis'),
        ];
    }

    /** @return WP_REST_Response|WP_Error */
    private function handle(callable $fn)
    {
        try {
            return self::noStore(new WP_REST_Response($fn()));
        } catch (ServiceException $e) {
            return new WP_Error($e->errorCode(), $e->getMessage(), ['status' => $e->httpStatus()] + $e->data());
        }
    }

    /** Responses carry member references and emails: never let a browser or proxy cache them. */
    private static function noStore(WP_REST_Response $response): WP_REST_Response
    {
        $response->header('Cache-Control', 'no-store');
        return $response;
    }
}
