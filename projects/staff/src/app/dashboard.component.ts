import {Component, EventEmitter, OnInit, Output, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {ApiService} from './api.service';
import {DashboardData} from './models';
import {formatDate, pounds} from './format';

/**
 * The top of the staff screen: this month's money, what is unpaid or about to expire, the latest payments,
 * and the requests someone should look at.
 */
@Component({
  selector: 'stj-dashboard',
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    @if (data(); as d) {
      @if (d.attention.length) {
        <div class="notice notice-warning stj-attention">
          <p><strong>Needs attention</strong></p>
          <ul>
            @for (a of d.attention; track a.request.id + a.reason) {
              <li><a [href]="'#/request/' + a.request.id" (click)="go($event, a.request.id)">{{ a.request.display_name }}</a>
                · {{ a.request.request_type_label }} · {{ a.reason }}
                @if (a.since) { <span class="stj-muted">({{ formatDate(a.since) }})</span> }</li>
            }
          </ul>
        </div>
      }

      <div class="stj-tiles">
        <a class="stj-tile" href="#/report">
          <span class="stj-tile-label">Received in {{ d.month.label }}</span>
          <span class="stj-tile-value">{{ pounds(d.month.received_pence) }}</span>
          <span class="stj-muted">{{ d.month.payments }} {{ d.month.payments === 1 ? 'payment' : 'payments' }}@if (d.month.refunded_pence) {, {{ pounds(d.month.refunded_pence) }} refunded}</span>
        </a>
        <div class="stj-tile">
          <span class="stj-tile-label">Awaiting payment</span>
          <span class="stj-tile-value">{{ pounds(d.month.outstanding_pence) }}</span>
          <span class="stj-muted">{{ d.month.outstanding }} open {{ d.month.outstanding === 1 ? 'link' : 'links' }}</span>
        </div>
        <div class="stj-tile">
          <span class="stj-tile-label">Unpaid links ending soon</span>
          <span class="stj-tile-value">{{ d.expiring.length }}</span>
          @for (r of d.expiring.slice(0, 3); track r.id) {
            <span class="stj-muted"><a [href]="'#/request/' + r.id" (click)="go($event, r.id)">{{ r.display_name }}</a> · stops working {{ formatDate(r.expires_at) }}</span>
          } @empty {
            <span class="stj-muted">None in the next 3 days</span>
          }
        </div>
        <div class="stj-tile stj-tile--wide">
          <span class="stj-tile-label">Latest payments</span>
          @for (r of d.recent_paid; track r.id) {
            <span><a [href]="'#/request/' + r.id" (click)="go($event, r.id)">{{ r.display_name }}</a> {{ r.amount_formatted }}
              <span class="stj-muted">{{ formatDate(r.paid_at) }}</span></span>
          } @empty {
            <span class="stj-muted">None yet</span>
          }
        </div>
      </div>
    }
  `,
})
export class DashboardComponent implements OnInit {
  @Output() readonly open = new EventEmitter<number>();

  private readonly api = inject(ApiService);
  readonly data = signal<DashboardData | null>(null);
  readonly formatDate = formatDate;
  readonly pounds = pounds;

  ngOnInit(): void {
    // The dashboard is a convenience: if it fails, the list below still works, so stay quiet.
    this.api.dashboard().subscribe({next: d => this.data.set(d), error: () => this.data.set(null)});
  }

  go(event: Event, id: number): void {
    event.preventDefault();
    this.open.emit(id);
  }
}
