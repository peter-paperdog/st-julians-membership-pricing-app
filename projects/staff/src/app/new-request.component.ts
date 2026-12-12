import {Component, EventEmitter, Input, OnInit, Output, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {FormsModule} from '@angular/forms';
import {LowerCasePipe} from '@angular/common';
import {ApiService} from './api.service';
import {ApiError, Preview, RequestForm, RequestTypeInfo, StaffConfig} from './models';
import {expiryLabel, formatDate, pounds, statusClass, statusLabel} from './format';
import {FeeCalculatorComponent, FeeResult} from './fee-calculator.component';

/** What happened when the link was created: emailed (true), not emailed on purpose (null), or the email failed. */
export interface Created {
  id: number;
  emailed: boolean | null;
}

/** Hints for the optional reference, by request type. */
const REFERENCE_HINTS: Record<string, string> = {
  new_membership: 'Optional. Only if the Club Secretary gave the application a reference.',
  membership_renewal: 'Optional. The member\'s membership number, if you have it.',
  booking_deposit: 'Optional. For example the booking date or event, so you can find it later.',
};

/**
 * Two steps: fill in → the server validates and shows what will be created (preview),
 * then staff confirm. The preview's idempotency key makes a double click or a resubmit
 * return the same request instead of creating a second link. When there is an email address,
 * the link is emailed straight away unless staff untick that on the review step.
 */
@Component({
  selector: 'stj-new-request',
  imports: [FormsModule, FeeCalculatorComponent, LowerCasePipe],
  host: {'(input)': 'clearError($event)', '(change)': 'clearError($event)'},
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    @if (error(); as e) {
      <div class="notice notice-error" role="alert">
        <p>{{ hasFieldErrors() ? 'Please correct the fields marked in red below.' : e.message }}</p>
      </div>
    }

    @if (!preview()) {
      <div class="stj-card">
        <h2>New payment request</h2>
        <p class="stj-muted">The member receives a link to pay this exact amount once, by card. {{ whoIsNotified() }}</p>
        <form (ngSubmit)="review()" #f="ngForm" novalidate>
          <table class="form-table" role="presentation">
            <tr>
              <th scope="row"><label for="stj-type">Payment for</label></th>
              <td>
                <select id="stj-type" name="request_type" [(ngModel)]="form.request_type" (ngModelChange)="typeChanged()" required>
                  <option value="" disabled>Choose…</option>
                  @for (t of config.request_types; track t.id) {
                    <option [value]="t.id">{{ t.label }}</option>
                  }
                </select>
                @if (fieldError('request_type'); as m) { <span class="stj-field-error">{{ m }}</span> }
              </td>
            </tr>
            <tr>
              <th scope="row"><label for="stj-name">Member's name</label></th>
              <td>
                <input id="stj-name" type="text" name="member_name" class="regular-text" [(ngModel)]="form.member_name"
                       maxlength="100" autocomplete="off" required aria-describedby="stj-name-help">
                <p class="description" id="stj-name-help">The person paying, as it should appear on the email and the payment page.</p>
                @if (fieldError('member_name'); as m) { <span class="stj-field-error">{{ m }}</span> }
              </td>
            </tr>
            <tr>
              <th scope="row"><label for="stj-ref">{{ selectedType()?.reference_label ?? 'Reference' }}</label></th>
              <td>
                <input id="stj-ref" type="text" name="member_reference" class="regular-text" [(ngModel)]="form.member_reference"
                       maxlength="40" autocomplete="off" aria-describedby="stj-ref-help">
                <p class="description" id="stj-ref-help">{{ referenceHint() }}</p>
                @if (fieldError('member_reference'); as m) { <span class="stj-field-error">{{ m }}</span> }
              </td>
            </tr>
            <tr>
              <th scope="row"><label for="stj-amount">Amount (£)</label></th>
              <td>
                <div class="stj-inline">
                  <input id="stj-amount" type="text" name="amount" inputmode="decimal" placeholder="e.g. 925.00" [(ngModel)]="form.amount"
                         autocomplete="off" required class="stj-money" aria-describedby="stj-amount-help">
                  @if (isMembership() && !showFee()) {
                    <button type="button" class="button" (click)="showFee.set(true)">Work out the fee…</button>
                  }
                </div>
                <p class="description" id="stj-amount-help">Between {{ pounds(config.min_amount_pence) }} and {{ pounds(config.max_amount_pence) }}.</p>
                @if (feeBasisApplies()) { <p class="stj-basis">Worked out: {{ form.fee_basis }}</p> }
                @if (fieldError('amount'); as m) { <span class="stj-field-error">{{ m }}</span> }
                @if (showFee() && isMembership()) {
                  <stj-fee-calculator [requestType]="form.request_type" (used)="useFee($event)" (closed)="showFee.set(false)" />
                }
              </td>
            </tr>
            <tr>
              <th scope="row"><label for="stj-email">Member's email</label></th>
              <td>
                <input id="stj-email" name="email" type="email" class="regular-text" [(ngModel)]="form.email" autocomplete="off">
                <p class="description">Optional. With an email address the link{{ config.notifications.member_receipts ? ', a reminder and a receipt' : ' and a reminder' }} can be emailed from here; without one you copy the link and send it yourself.</p>
                @if (fieldError('email'); as m) { <span class="stj-field-error">{{ m }}</span> }
              </td>
            </tr>
            <tr>
              <th scope="row"><label for="stj-expiry">Link valid for</label></th>
              <td>
                <select id="stj-expiry" name="expires_in_days" [(ngModel)]="form.expires_in_days">
                  @for (d of config.expiry_options; track d) { <option [ngValue]="d">{{ expiryLabel(d) }}</option> }
                </select>
                <p class="description">After this the link stops working and the member needs a new one.</p>
                @if (fieldError('expires_in_days'); as m) { <span class="stj-field-error">{{ m }}</span> }
              </td>
            </tr>
            <tr>
              <th scope="row">Reminder</th>
              <td>
                <label><input type="checkbox" name="reminder" [(ngModel)]="form.reminder" [disabled]="!form.email.trim()">
                  {{ reminderLabel() }}</label>
                @if (!form.email.trim()) { <p class="description">Add the member's email address to send a reminder.</p> }
                @if (fieldError('reminder'); as m) { <span class="stj-field-error">{{ m }}</span> }
              </td>
            </tr>
            @if (selectedType()?.requires_secretary_approval) {
              <tr>
                <th scope="row">Approval</th>
                <td>
                  <label><input type="checkbox" name="secretary_approved" [(ngModel)]="form.secretary_approved">
                    The Club Secretary has approved this new membership</label>
                  @if (fieldError('secretary_approved'); as m) { <span class="stj-field-error">{{ m }}</span> }
                </td>
              </tr>
            }
          </table>
          <div class="stj-actions">
            <button type="submit" class="button button-primary" [disabled]="busy()">Review</button>
            <button type="button" class="button" (click)="cancelled.emit()">Cancel</button>
          </div>
        </form>
      </div>
    } @else {
      @if (preview(); as p) {
        <div class="stj-card">
          <h2>Check the details</h2>
          <table class="stj-summary">
            <tr><th>Payment for</th><td>{{ p.request.request_type_label }}</td></tr>
            <tr><th>Member's name</th><td><strong>{{ p.request.member_name }}</strong></td></tr>
            @if (p.request.member_reference) {
              <tr><th>{{ p.request.reference_label }}</th><td>{{ p.request.member_reference }}</td></tr>
            }
            <tr><th>Amount</th><td><strong>{{ p.request.amount_formatted }}</strong></td></tr>
            @if (p.request.fee_basis) { <tr><th>Worked out</th><td>{{ p.request.fee_basis }}</td></tr> }
            <tr><th>Member's email</th><td>{{ p.request.email ?? '(none: you will copy the link yourself)' }}</td></tr>
            <tr><th>Link valid until</th><td>{{ p.request.expires_at ? formatDate(p.request.expires_at) : 'No expiry' }}</td></tr>
            <tr><th>Reminder</th><td>{{ p.request.remind_at ? 'Emailed on ' + formatDate(p.request.remind_at) + ' if still unpaid' : 'None' }}</td></tr>
            @if (p.request.email && config.notifications.member_receipts) {
              <tr><th>Receipt</th><td>Emailed to the member when they pay</td></tr>
            }
            @if (p.request.secretary_approved) {
              <tr><th>Approval</th><td>Club Secretary approved</td></tr>
            }
            @if (p.provider?.mode === 'test') {
              <tr><th>Test mode</th><td>The member can only pay with a test card: no real money is taken.</td></tr>
            }
          </table>

          @if (p.request.email && config.can_send_email) {
            <p class="stj-send-now">
              <label><input type="checkbox" name="sendNow" [(ngModel)]="sendNow">
                Email the link to <strong>{{ p.request.email }}</strong> as soon as it is created</label>
            </p>
          }

          @if (p.open_requests.length) {
            <div class="stj-confirm">
              <p><strong>{{ p.request.member_name }} already has an open {{ p.request.request_type_label | lowercase }} request:</strong></p>
              <ul>
                @for (o of p.open_requests; track o.id) {
                  <li><a [href]="'#/request/' + o.id">{{ o.public_id }}</a>: {{ o.amount_formatted }},
                    <span [class]="statusClass(o)">{{ statusLabel(o) }}</span>, created {{ formatDate(o.created_at) }}</li>
                }
              </ul>
              <label><input type="checkbox" [(ngModel)]="confirmReplace" name="confirmReplace">
                Cancel {{ p.open_requests.length === 1 ? 'it' : 'them' }} and create this request instead</label>
            </div>
          }

          @if (p.recently_paid.length) {
            <div class="stj-confirm">
              <p><strong>{{ p.request.member_name }} already paid a {{ p.request.request_type_label | lowercase }} recently:</strong></p>
              <ul>
                @for (o of p.recently_paid; track o.id) {
                  <li><a [href]="'#/request/' + o.id">{{ o.public_id }}</a>: {{ o.amount_formatted }}, paid {{ formatDate(o.paid_at) }}</li>
                }
              </ul>
              <label><input type="checkbox" [(ngModel)]="confirmDuplicate" name="confirmDuplicate">
                I have checked that this is not a duplicate</label>
            </div>
          }

          <div class="stj-actions">
            <button type="button" class="button button-primary" (click)="create(p)" [disabled]="busy() || !canCreate(p)">
              {{ busy() ? 'Creating link…' : (sendNow && p.request.email && config.can_send_email ? 'Create and email the link' : 'Create payment link') }}
            </button>
            <button type="button" class="button" (click)="edit()" [disabled]="busy()">Change details</button>
          </div>
        </div>
      }
    }
  `,
})
export class NewRequestComponent implements OnInit {
  @Input({required: true}) config!: StaffConfig;
  @Output() readonly created = new EventEmitter<Created>();
  @Output() readonly cancelled = new EventEmitter<void>();

  private readonly api = inject(ApiService);
  readonly preview = signal<Preview | null>(null);
  readonly error = signal<ApiError | null>(null);
  readonly busy = signal(false);
  readonly showFee = signal(false);
  /** The amount the calculator filled in; the basis is dropped if staff change it afterwards. */
  private feeAmount: string | null = null;

  form: RequestForm = {request_type: '', member_name: '', member_reference: '', amount: '', email: '', secretary_approved: false, expires_in_days: 14, reminder: false};
  sendNow = true;
  confirmReplace = false;
  confirmDuplicate = false;

  readonly formatDate = formatDate;
  readonly statusLabel = statusLabel;
  readonly statusClass = statusClass;
  readonly expiryLabel = expiryLabel;
  readonly pounds = pounds;

  ngOnInit(): void {
    this.form.expires_in_days = this.config.default_expiry_days;
    if (this.config.request_types.length === 1) {
      this.form.request_type = this.config.request_types[0].id;
    }
  }

  selectedType(): RequestTypeInfo | undefined {
    return this.config.request_types.find(t => t.id === this.form.request_type);
  }

  isMembership(): boolean {
    return this.form.request_type === 'new_membership' || this.form.request_type === 'membership_renewal';
  }

  typeChanged(): void {
    this.clearFee();
    this.showFee.set(false);
  }

  useFee(fee: FeeResult): void {
    this.form.amount = fee.amount;
    this.form.fee_basis = fee.basis;
    this.feeAmount = fee.amount;
    this.showFee.set(false);
    const e = this.error();
    if (e?.fields['amount']) {
      const {amount: _, ...fields} = e.fields;
      this.error.set(Object.keys(fields).length ? {...e, fields} : null);
    }
  }

  feeBasisApplies(): boolean {
    return !!this.form.fee_basis && this.feeAmount !== null && this.form.amount.trim() === this.feeAmount;
  }

  private clearFee(): void {
    this.form.fee_basis = undefined;
    this.feeAmount = null;
  }

  reminderLabel(): string {
    const n = this.config.notifications;
    return this.form.expires_in_days > 0
      ? `Email the member a reminder ${n.reminder_days_before_expiry} days before the link expires, if still unpaid`
      : `Email the member a reminder after ${n.reminder_days_without_expiry} days, if still unpaid`;
  }

  whoIsNotified(): string {
    const extra = this.config.notifications.extra_recipients;
    return 'You get an email when it is paid' + (extra ? `, and so ${extra === 1 ? 'does 1 club address' : `do ${extra} club addresses`}.` : '.');
  }

  fieldError(field: string): string | undefined {
    return this.error()?.fields[field];
  }

  hasFieldErrors(): boolean {
    return Object.keys(this.error()?.fields ?? {}).length > 0;
  }

  referenceHint(): string {
    return REFERENCE_HINTS[this.form.request_type] ?? 'Optional.';
  }

  /** A field's error goes as soon as staff change that field, so an old message never sits next to a fixed value. */
  clearError(event: Event): void {
    const name = (event.target as HTMLInputElement | null)?.name;
    const e = this.error();
    if (!e || !name) {
      return;
    }
    const field = name === 'fee_basis' ? 'amount' : name;
    if (field in e.fields) {
      const fields = {...e.fields};
      delete fields[field];
      this.error.set(Object.keys(fields).length ? {...e, fields} : null);
    }
  }

  /** After a refused review, move to the first field that needs correcting. */
  private focusFirstError(): void {
    setTimeout(() => {
      const first = document.querySelector('stj-new-request .stj-field-error');
      const input = first?.closest('td')?.querySelector<HTMLElement>('input, select');
      first?.scrollIntoView?.({block: 'center'});
      input?.focus();
    });
  }

  review(): void {
    if (!this.selectedType()?.requires_secretary_approval) {
      this.form.secretary_approved = false;
    }
    if (!this.form.email.trim()) {
      this.form.reminder = false;
    }
    if (!this.feeBasisApplies()) {
      this.clearFee();
    }
    this.busy.set(true);
    this.error.set(null);
    this.api.preview(this.form).subscribe({
      next: p => {
        this.confirmReplace = false;
        this.confirmDuplicate = false;
        this.sendNow = true;
        this.preview.set(p);
        this.busy.set(false);
      },
      error: (e: ApiError) => {
        this.error.set(e);
        this.busy.set(false);
        this.focusFirstError();
      },
    });
  }

  edit(): void {
    this.preview.set(null);
    this.error.set(null);
  }

  canCreate(p: Preview): boolean {
    return (!p.open_requests.length || this.confirmReplace) && (!p.recently_paid.length || this.confirmDuplicate);
  }

  create(p: Preview): void {
    this.busy.set(true);
    this.error.set(null);
    const replace = this.confirmReplace ? p.open_requests.map(o => o.id) : [];
    const email = this.sendNow && !!p.request.email && this.config.can_send_email;
    this.api.create(this.form, p.idempotency_key, replace).subscribe({
      next: r => {
        if (!email || r.status !== 'active') {
          this.created.emit({id: r.id, emailed: null});
          return;
        }
        this.api.action(r.id, 'send-email').subscribe({
          next: () => this.created.emit({id: r.id, emailed: true}),
          error: () => this.created.emit({id: r.id, emailed: false}),
        });
      },
      error: (e: ApiError) => {
        this.busy.set(false);
        this.error.set(e);
        if (['open_request_exists', 'invalid_request', 'invalid_idempotency_key'].includes(e.code)) {
          // Something changed since the preview (another open request, or the form expired): review again.
          this.preview.set(null);
        }
      },
    });
  }
}
