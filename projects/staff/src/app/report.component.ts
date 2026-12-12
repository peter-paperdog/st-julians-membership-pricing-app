import {Component, Input, OnInit, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {FormsModule} from '@angular/forms';
import {ApiService} from './api.service';
import {ReportSummary, StaffConfig} from './models';
import {formatDate, pounds} from './format';

export type Preset = 'this_month' | 'last_month' | 'this_year' | 'last_year' | 'custom';

/** Local calendar date as YYYY-MM-DD (staff work in the UK, like the report). */
export function ymd(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** First and last day of a preset period, relative to today. */
export function presetRange(preset: Exclude<Preset, 'custom'>, today: Date = new Date()): {from: string; to: string} {
  const y = today.getFullYear();
  const m = today.getMonth();
  switch (preset) {
    case 'this_month':
      return {from: ymd(new Date(y, m, 1)), to: ymd(new Date(y, m + 1, 0))};
    case 'last_month':
      return {from: ymd(new Date(y, m - 1, 1)), to: ymd(new Date(y, m, 0))};
    case 'this_year':
      return {from: `${y}-01-01`, to: `${y}-12-31`};
    case 'last_year':
      return {from: `${y - 1}-01-01`, to: `${y - 1}-12-31`};
  }
}

/**
 * Money in and out over a period, per payment type, and the CSV for the accounts. Payments count on the day
 * they were paid, refunds on the day they were made (UK days). Live and test payments are reported apart.
 */
@Component({
  selector: 'stj-report',
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    <div class="stj-card">
      <h2>Report</h2>
      <form class="stj-fields stj-fields--bar" (ngSubmit)="load()">
        <div class="stj-field">
          <label for="stj-report-preset">Period</label>
          <select id="stj-report-preset" name="preset" [(ngModel)]="preset" (ngModelChange)="presetChanged()">
            <option value="this_month">This month</option>
            <option value="last_month">Last month</option>
            <option value="this_year">This year</option>
            <option value="last_year">Last year</option>
            <option value="custom">Choose dates…</option>
          </select>
        </div>
        <div class="stj-field">
          <label for="stj-report-from">From</label>
          <input id="stj-report-from" type="date" name="from" [(ngModel)]="from" (ngModelChange)="preset = 'custom'" required>
        </div>
        <div class="stj-field">
          <label for="stj-report-to">To</label>
          <input id="stj-report-to" type="date" name="to" [(ngModel)]="to" (ngModelChange)="preset = 'custom'" required>
        </div>
        <div class="stj-field">
          <label for="stj-report-mode">Payments</label>
          <select id="stj-report-mode" name="mode" [(ngModel)]="mode">
            <option value="live">Real payments</option>
            <option value="test">Test payments</option>
          </select>
        </div>
        <div class="stj-field stj-field--action">
          <button type="submit" class="button" [disabled]="busy()">Show</button>
        </div>
      </form>
      <p class="description">Payments count on the day they were paid and refunds on the day they were made (UK time).
        Payments of the wrong amount are not included: they show as alerts on the request.</p>
    </div>

    @if (error()) {
      <div class="notice notice-error"><p>{{ error() }}</p></div>
    }

    @if (summary(); as s) {
      <div class="stj-card">
        @if (s.mode === 'test') {
          <div class="notice notice-warning inline"><p>Test payments: no real money.</p></div>
        }
        <table class="widefat striped stj-report">
          <thead>
            <tr>
              <th>Payment for</th><th class="stj-amount">Payments</th><th class="stj-amount">Received</th>
              <th class="stj-amount">Refunds</th><th class="stj-amount">Refunded</th><th class="stj-amount">Net</th>
              <th class="stj-amount">Unpaid now</th>
            </tr>
          </thead>
          <tbody>
            @for (r of s.rows; track r.request_type) {
              <tr>
                <td>{{ r.label }}</td>
                <td class="stj-amount">{{ r.payments }}</td>
                <td class="stj-amount">{{ pounds(r.received_pence) }}</td>
                <td class="stj-amount">{{ r.refunds }}</td>
                <td class="stj-amount">{{ r.refunded_pence ? '−' + pounds(r.refunded_pence) : pounds(0) }}</td>
                <td class="stj-amount"><strong>{{ pounds(r.net_pence) }}</strong></td>
                <td class="stj-amount">{{ r.outstanding ? r.outstanding + ' · ' + pounds(r.outstanding_pence) : '–' }}</td>
              </tr>
            }
          </tbody>
          <tfoot>
            <tr>
              <th>Total</th>
              <th class="stj-amount">{{ s.total.payments }}</th>
              <th class="stj-amount">{{ pounds(s.total.received_pence) }}</th>
              <th class="stj-amount">{{ s.total.refunds }}</th>
              <th class="stj-amount">{{ s.total.refunded_pence ? '−' + pounds(s.total.refunded_pence) : pounds(0) }}</th>
              <th class="stj-amount">{{ pounds(s.total.net_pence) }}</th>
              <th class="stj-amount">{{ s.total.outstanding ? s.total.outstanding + ' · ' + pounds(s.total.outstanding_pence) : '–' }}</th>
            </tr>
          </tfoot>
        </table>
        <div class="stj-actions">
          <button type="button" class="button button-primary" (click)="download()" [disabled]="busy()">Download CSV</button>
          <span class="stj-muted">One row per payment and refund, for the accounts. Member email addresses are not included.</span>
        </div>
        @if (notice()) { <div class="notice notice-success inline" role="status"><p>{{ notice() }}</p></div> }
      </div>

      <div class="stj-card">
        <h2>Payments and refunds</h2>
        @if (s.transactions.length) {
          <table class="widefat striped">
            <thead>
              <tr><th>Date</th><th>Member</th><th>Payment for</th><th class="stj-amount">Amount</th><th>Status</th></tr>
            </thead>
            <tbody>
              @for (t of s.transactions; track $index) {
                <tr (click)="open(t.request_id)" (keydown.enter)="open(t.request_id)" tabindex="0">
                  <td>{{ formatDate(t.at) }}</td>
                  <td><a [href]="'#/request/' + t.request_id">{{ t.name || t.reference || t.public_id }}</a></td>
                  <td>{{ t.type }}</td>
                  <td class="stj-amount">{{ t.amount_pence < 0 ? '−' + pounds(-t.amount_pence) : pounds(t.amount_pence) }}</td>
                  <td>{{ t.kind === 'Refund' ? t.status + (t.note ? ' (' + t.note + ')' : '') : t.status }}</td>
                </tr>
              }
            </tbody>
          </table>
        } @else {
          <p class="stj-muted">No payments or refunds in this period.</p>
        }
      </div>
    }
  `,
})
export class ReportComponent implements OnInit {
  @Input({required: true}) config!: StaffConfig;

  private readonly api = inject(ApiService);
  readonly summary = signal<ReportSummary | null>(null);
  readonly error = signal('');
  readonly notice = signal('');
  readonly busy = signal(false);
  readonly formatDate = formatDate;

  open(id: number): void {
    location.hash = '#/request/' + id;
  }

  preset: Preset = 'this_month';
  from = '';
  to = '';
  mode: 'live' | 'test' = 'live';
  readonly pounds = pounds;

  ngOnInit(): void {
    this.mode = this.config.provider?.mode ?? 'live';
    this.presetChanged();
  }

  presetChanged(): void {
    if (this.preset !== 'custom') {
      ({from: this.from, to: this.to} = presetRange(this.preset));
      this.load();
    }
  }

  load(): void {
    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    this.api.reportSummary(this.from, this.to, this.mode).subscribe({
      next: s => {
        this.summary.set(s);
        this.busy.set(false);
      },
      error: e => {
        this.summary.set(null);
        this.error.set(e.message);
        this.busy.set(false);
      },
    });
  }

  download(): void {
    this.busy.set(true);
    this.error.set('');
    this.api.reportExport(this.from, this.to, this.mode).subscribe({
      next: x => {
        this.busy.set(false);
        this.save(x.filename, x.csv);
        this.notice.set(`Downloaded ${x.filename} (${x.rows} ${x.rows === 1 ? 'row' : 'rows'}).`);
      },
      error: e => {
        this.busy.set(false);
        this.error.set(e.message);
      },
    });
  }

  /** Saves text as a file through a temporary link (no server round trip without the nonce). */
  protected save(filename: string, content: string): void {
    const url = URL.createObjectURL(new Blob([content], {type: 'text/csv;charset=utf-8'}));
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
}
