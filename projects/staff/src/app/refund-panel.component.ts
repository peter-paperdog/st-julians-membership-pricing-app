import {Component, EventEmitter, Input, OnChanges, Output, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {FormsModule} from '@angular/forms';
import {ApiService} from './api.service';
import {ApiError, PaymentRequestDetail, RefundForm, StaffConfig} from './models';
import {formatDate, pounds, refundStatusLabel} from './format';

/**
 * Refunds for a paid request: the list (including refunds made in the provider's dashboard) and,
 * for staff allowed to refund, a form. The idempotency key lives as long as one refund attempt,
 * so pressing "Refund" again after an unclear provider response repeats it instead of refunding twice.
 */
@Component({
  selector: 'stj-refund-panel',
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    @if (r.refunds.length || canRefund()) {
      <div class="stj-card">
        <h2>Refunds</h2>
        @if (r.refunds.length) {
          <table class="widefat striped stj-refunds">
            <thead><tr><th>Date</th><th class="stj-amount">Amount</th><th>Reason</th><th>Status</th><th>By</th></tr></thead>
            <tbody>
              @for (f of r.refunds; track f.id) {
                <tr>
                  <td>{{ formatDate(f.created_at) }}</td>
                  <td class="stj-amount">{{ f.amount_formatted }}</td>
                  <td>{{ reasonLabel(f.reason) }}@if (f.note) { <br><span class="stj-muted">{{ f.note }}</span> }</td>
                  <td>{{ refundStatusLabel(f.status) }}@if (f.last_error && f.status !== 'succeeded') { <br><span class="stj-muted">{{ f.last_error }}</span> }</td>
                  <td>{{ f.created_by ?? '—' }}</td>
                </tr>
              }
            </tbody>
          </table>
          <p class="stj-muted">Refunded {{ r.refunded_formatted }} of {{ r.amount_formatted }}.
            Card refunds usually reach the member within 5–10 working days.</p>
        }

        @if (canRefund()) {
          @if (!open()) {
            <div class="stj-actions">
              <button type="button" class="button" (click)="start()">Refund…</button>
            </div>
          } @else {
            <form (ngSubmit)="submit()" novalidate>
              <table class="form-table" role="presentation">
                <tr>
                  <th scope="row"><label for="stj-refund-amount">Amount (£)</label></th>
                  <td>
                    <input id="stj-refund-amount" type="text" name="amount" inputmode="decimal" class="stj-money" [(ngModel)]="form.amount"
                           (ngModelChange)="confirmed = false" autocomplete="off" required>
                    <p class="description">Up to {{ pounds(r.refundable_pence) }}.</p>
                    @if (fieldError('amount'); as m) { <span class="stj-field-error">{{ m }}</span> }
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="stj-refund-reason">Reason</label></th>
                  <td>
                    <select id="stj-refund-reason" name="reason" [(ngModel)]="form.reason" required>
                      @for (o of reasons(); track o.id) { <option [value]="o.id">{{ o.label }}</option> }
                    </select>
                    @if (fieldError('reason'); as m) { <span class="stj-field-error">{{ m }}</span> }
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="stj-refund-note">Note</label></th>
                  <td>
                    <input id="stj-refund-note" type="text" name="note" class="regular-text" maxlength="200" [(ngModel)]="form.note" autocomplete="off">
                    <p class="description">{{ form.reason === 'other' ? 'Required: why is this being refunded?' : 'Optional, for the club\\'s records.' }}</p>
                    @if (fieldError('note'); as m) { <span class="stj-field-error">{{ m }}</span> }
                  </td>
                </tr>
              </table>
              <label class="stj-confirm-line"><input type="checkbox" name="confirmed" [(ngModel)]="confirmed">
                Send {{ amountLabel() }} back to the member's card. This cannot be undone.</label>
              @if (error(); as e) { <div class="notice notice-error inline" role="alert"><p>{{ e.message }}</p></div> }
              <div class="stj-actions">
                <button type="submit" class="button button-primary" [disabled]="busy() || !confirmed">
                  {{ busy() ? 'Refunding…' : 'Refund ' + amountLabel() }}
                </button>
                <button type="button" class="button" [disabled]="busy()" (click)="open.set(false)">Close</button>
              </div>
            </form>
          }
        }
        @if (notice()) { <div class="notice notice-success inline" role="status"><p>{{ notice() }}</p></div> }
      </div>
    }
  `,
})
export class RefundPanelComponent implements OnChanges {
  @Input({required: true}) r!: PaymentRequestDetail;
  @Input({required: true}) config!: StaffConfig;
  @Output() readonly updated = new EventEmitter<PaymentRequestDetail>();

  private readonly api = inject(ApiService);
  readonly open = signal(false);
  readonly busy = signal(false);
  readonly error = signal<ApiError | null>(null);
  readonly notice = signal('');

  form: RefundForm = {amount: '', reason: 'requested_by_customer', note: ''};
  confirmed = false;
  private key = '';

  readonly formatDate = formatDate;
  readonly pounds = pounds;
  readonly refundStatusLabel = refundStatusLabel;

  ngOnChanges(): void {
    if (!this.canRefund()) {
      this.open.set(false);
    }
  }

  canRefund(): boolean {
    return this.config.can_refund && this.r.status === 'paid' && this.r.refundable_pence > 0;
  }

  reasons(): {id: string; label: string}[] {
    return Object.entries(this.config.refund_reasons).map(([id, label]) => ({id, label}));
  }

  reasonLabel(id: string): string {
    return this.config.refund_reasons[id] ?? id;
  }

  amountLabel(): string {
    const n = Number(this.form.amount.replace(/[£,\s]/g, ''));
    return Number.isFinite(n) && n > 0 ? pounds(Math.round(n * 100)) : 'the amount';
  }

  fieldError(field: string): string | undefined {
    return this.error()?.fields[field];
  }

  start(): void {
    this.form = {amount: (this.r.refundable_pence / 100).toFixed(2), reason: 'requested_by_customer', note: ''};
    this.confirmed = false;
    this.error.set(null);
    this.notice.set('');
    this.key = crypto.randomUUID();
    this.open.set(true);
  }

  submit(): void {
    if (!this.confirmed || this.busy()) {
      return;
    }
    this.busy.set(true);
    this.error.set(null);
    this.api.refund(this.r.id, this.form, this.key).subscribe({
      next: r => {
        this.busy.set(false);
        this.open.set(false);
        this.notice.set(`Refunded ${this.amountLabel()}.`);
        this.updated.emit(r);
      },
      error: (e: ApiError) => {
        this.busy.set(false);
        this.error.set(e);
        // Keep the key only while the outcome is unknown, so "Refund" again replays the same refund.
        if (e.code !== 'refund_unconfirmed') {
          this.key = crypto.randomUUID();
          this.confirmed = false;
        }
      },
    });
  }
}
