import {Component, EventEmitter, Input, OnChanges, OnDestroy, Output, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {ApiService, RequestAction} from './api.service';
import {PaymentRequestDetail, StaffConfig} from './models';
import {eventLabel, formatDate, isWarningEvent, statusClass, statusLabel} from './format';
import {RefundPanelComponent} from './refund-panel.component';

@Component({
  selector: 'stj-request-detail',
  imports: [RefundPanelComponent],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    <p><a href="#/" (click)="back.emit(); $event.preventDefault()">← All payment requests</a></p>

    @if (error() && !r()) {
      <div class="notice notice-error"><p>{{ error() }}</p></div>
    }

    @if (r(); as r) {
      <div class="stj-card">
        <h2>{{ r.public_id }} <span [class]="statusClass(r)" style="vertical-align: middle">{{ statusLabel(r) }}</span></h2>
        <table class="stj-summary">
          <tr><th>Payment for</th><td>{{ r.request_type_label }}</td></tr>
          <tr><th>{{ r.reference_label }}</th><td><strong>{{ r.member_reference }}</strong></td></tr>
          <tr><th>Amount</th><td><strong>{{ r.amount_formatted }}</strong></td></tr>
          @if (feeBasis(r); as basis) { <tr><th>Worked out</th><td>{{ basis }}</td></tr> }
          <tr><th>Member's email</th><td>{{ r.email ?? '(none)' }}</td></tr>
          <tr><th>Created</th><td>{{ formatDate(r.created_at) }} by {{ r.created_by ?? 'unknown' }}</td></tr>
          @if (r.paid_at) { <tr><th>Paid</th><td>{{ formatDate(r.paid_at) }} <span class="stj-muted">({{ r.provider_payment_ref }})</span></td></tr> }
          @if (r.cancelled_at) { <tr><th>Cancelled</th><td>{{ formatDate(r.cancelled_at) }}</td></tr> }
          @if (r.status === 'active' || r.status === 'creating' || r.status === 'failed') {
            <tr><th>Link valid until</th><td>{{ r.expires_at ? formatDate(r.expires_at) : 'No expiry' }}</td></tr>
          }
          @if (r.remind_at) {
            <tr><th>Reminder</th><td>{{ reminderText(r) }}</td></tr>
          }
          @if (r.refunded_pence > 0) { <tr><th>Refunded</th><td>{{ r.refunded_formatted }}</td></tr> }
          <tr><th>Provider</th><td>{{ r.provider }} ({{ r.provider_mode }})
            @if (r.provider_link_id) { <span class="stj-muted"> · link {{ r.provider_link_id }}</span> }</td></tr>
        </table>

        @if (r.last_error && r.status !== 'paid' && r.status !== 'active') {
          <div class="notice notice-error inline"><p>{{ r.last_error }}</p></div>
        }
        @if (r.status === 'active' && r.expired) {
          <div class="notice notice-warning inline">
            <p>This link has expired: the club website no longer forwards members to the checkout, and the link is
              deactivated within the hour. Create a new request if the member still needs to pay.</p>
          </div>
        }
        @if (r.status === 'creating' && !r.unconfirmed) {
          <p>The payment link is being created…</p>
        }
        @if (r.status === 'creating' && r.unconfirmed) {
          <div class="notice notice-warning inline">
            <p>The payment provider did not confirm whether the link was created. Retry: this safely repeats the same
              attempt and cannot create a second link.</p>
          </div>
        }

        @if (r.payment_url) {
          <h3>Payment link</h3>
          <div class="stj-copy">
            <input type="text" readonly [value]="r.payment_url" aria-label="Payment link">
            <button type="button" class="button" (click)="copy(r.payment_url, 'Link copied.')">Copy link</button>
          </div>
        }
        @if (r.email_text) {
          <h3>Email to the member</h3>
          <p class="stj-muted">Subject: {{ r.email_subject }}</p>
          <div class="stj-copy">
            <textarea readonly aria-label="Email text">{{ r.email_text }}</textarea>
            <button type="button" class="button" (click)="copy(r.email_text, 'Email text copied.')">Copy text</button>
          </div>
        }

        <!-- Feedback sits next to the buttons, where staff are looking after a click. -->
        @if (error()) {
          <div class="notice notice-error inline" role="alert"><p>{{ error() }}</p></div>
        }
        @if (notice()) {
          <div class="notice notice-success inline" role="status"><p>{{ notice() }}</p></div>
        }

        @if (confirmCancel()) {
          <div class="stj-confirm">
            <p><strong>Cancel {{ r.public_id }}?</strong> The link stops working. If the member has already paid, the
              request is marked as paid instead.</p>
            <div class="stj-actions">
              <button type="button" class="button button-primary" [disabled]="busy()" (click)="run('cancel')">Yes, cancel the link</button>
              <button type="button" class="button" [disabled]="busy()" (click)="confirmCancel.set(false)">Keep it</button>
            </div>
          </div>
        } @else {
          <div class="stj-actions">
            @if (config.can_send_email && r.status === 'active' && r.email) {
              <button type="button" class="button button-primary" [disabled]="busy()" (click)="run('send-email')">Email the link to {{ r.email }}</button>
            }
            @if (r.provider_link_id && r.status !== 'paid') {
              <button type="button" class="button" [disabled]="busy()" (click)="run('refresh')">Check payment status</button>
            }
            @if (r.status === 'paid' && r.provider_payment_ref) {
              <button type="button" class="button" [disabled]="busy()" (click)="run('refresh')">Check refunds</button>
            }
            @if (config.can_manage && (r.status === 'failed' || (r.status === 'creating' && r.unconfirmed))) {
              <button type="button" class="button button-primary" [disabled]="busy()" (click)="run('retry')">Retry</button>
            }
            @if (config.can_manage && (r.status === 'active' || r.status === 'failed')) {
              <button type="button" class="button" [disabled]="busy()" (click)="confirmCancel.set(true)">Cancel request</button>
            }
            @if (r.replaces_id) {
              <a class="button button-link" [href]="'#/request/' + r.replaces_id">View the request this replaced</a>
            }
          </div>
        }
      </div>

      <stj-refund-panel [r]="r" [config]="config" (updated)="show($event)" />

      <div class="stj-card">
        <h2>History</h2>
        <ul class="stj-events">
          @for (e of r.events; track $index) {
            <li>
              <span class="stj-muted">{{ formatDate(e.created_at) }}</span> ·
              @if (isWarningEvent(e.event)) { <strong style="color: #b32d2e">{{ eventLabel(e.event) }}</strong> }
              @else { {{ eventLabel(e.event) }} }
              @if (e.user) { <span class="stj-muted"> by {{ e.user }}</span> }
              @if (e.details?.['error']) { <br><span class="stj-muted">{{ e.details?.['error'] }}</span> }
            </li>
          }
        </ul>
      </div>
    } @else if (!error()) {
      <p>Loading…</p>
    }
  `,
})
export class RequestDetailComponent implements OnChanges, OnDestroy {
  @Input({required: true}) id!: number;
  @Input({required: true}) config!: StaffConfig;
  @Output() readonly back = new EventEmitter<void>();
  @Output() readonly open = new EventEmitter<number>();

  private readonly api = inject(ApiService);
  readonly r = signal<PaymentRequestDetail | null>(null);
  readonly error = signal('');
  readonly notice = signal('');
  readonly busy = signal(false);
  readonly confirmCancel = signal(false);
  private poll: ReturnType<typeof setTimeout> | undefined;

  readonly formatDate = formatDate;
  readonly statusLabel = statusLabel;
  readonly statusClass = statusClass;
  readonly eventLabel = eventLabel;
  readonly isWarningEvent = isWarningEvent;

  feeBasis(r: PaymentRequestDetail): string | null {
    const basis = r.events.find(e => e.event === 'created')?.details?.['fee_basis'];
    return typeof basis === 'string' ? basis : null;
  }

  reminderText(r: PaymentRequestDetail): string {
    if (r.reminded_at) {
      return 'Emailed ' + formatDate(r.reminded_at);
    }
    return r.status === 'active' ? 'Will be emailed on ' + formatDate(r.remind_at) + ' if still unpaid' : 'Not sent (no longer needed)';
  }

  ngOnChanges(): void {
    this.r.set(null);
    this.notice.set('');
    this.confirmCancel.set(false);
    this.load();
  }

  ngOnDestroy(): void {
    clearTimeout(this.poll);
  }

  /** keepMessage: reload after a failed action without hiding why it failed. */
  private load(keepMessage = false): void {
    if (!keepMessage) {
      this.error.set('');
    }
    this.api.get(this.id).subscribe({
      next: r => this.show(r),
      error: e => this.error.set(e.message),
    });
  }

  show(r: PaymentRequestDetail): void {
    this.r.set(r);
    clearTimeout(this.poll);
    // A creation attempt still holding its lock settles within seconds: check again shortly.
    if (r.status === 'creating' && !r.unconfirmed) {
      this.poll = setTimeout(() => this.load(), 3000);
    }
  }

  run(action: RequestAction): void {
    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    const before = this.r()?.status;
    this.api.action(this.id, action).subscribe({
      next: r => {
        this.busy.set(false);
        this.confirmCancel.set(false);
        this.show(r);
        this.notice.set(this.successMessage(action, before, r));
      },
      error: e => {
        this.busy.set(false);
        this.confirmCancel.set(false);
        this.error.set(e.message);
        this.load(true);
      },
    });
  }

  private successMessage(action: RequestAction, before: string | undefined, r: PaymentRequestDetail): string {
    switch (action) {
      case 'send-email':
        return `Email sent to ${r.email}.`;
      case 'cancel':
        return 'The request has been cancelled and the link no longer works.';
      case 'retry':
        return r.status === 'active' ? 'The payment link has been created.' : 'Retried. See the status above.';
      default:
        if (before === 'paid') {
          return r.refunds.length ? 'Refunds are up to date with the payment provider.' : 'No refunds at the payment provider.';
        }
        return r.status === 'paid' ? 'Payment received.' : 'Not paid yet.';
    }
  }

  copy(text: string, message: string): void {
    navigator.clipboard.writeText(text).then(
      () => this.notice.set(message),
      () => this.error.set('Could not copy automatically. Select the text and copy it yourself.'),
    );
  }
}
