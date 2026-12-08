import {Component, EventEmitter, OnInit, Output, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {FormsModule} from '@angular/forms';
import {ApiService} from './api.service';
import {RequestList} from './models';
import {formatDate, statusClass, statusLabel} from './format';

@Component({
  selector: 'stj-request-list',
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    <ul class="subsubsub">
      @for (f of filters; track f.value; let last = $last) {
        <li>
          <a href="" (click)="setStatus(f.value); $event.preventDefault()" [class.current]="status === f.value">{{ f.label }}</a>
          @if (!last) { | }
        </li>
      }
    </ul>
    <form class="search-box" (ngSubmit)="load(1)" style="float: right; margin: 8px 0">
      <label class="screen-reader-text" for="stj-search">Search payment requests</label>
      <input type="search" id="stj-search" name="search" [(ngModel)]="search" placeholder="Reference, ID or email">
      <button type="submit" class="button">Search</button>
    </form>
    <div style="clear: both"></div>

    @if (error()) {
      <div class="notice notice-error"><p>{{ error() }}</p></div>
    }

    <table class="widefat striped" style="margin-top: 8px">
      <thead>
        <tr>
          <th>Request</th><th>For</th><th>Reference</th><th class="stj-amount">Amount</th>
          <th>Status</th><th>Created</th><th>By</th>
        </tr>
      </thead>
      <tbody>
        @if (data(); as d) {
          @for (r of d.items; track r.id) {
            <tr (click)="open.emit(r.id)" (keydown.enter)="open.emit(r.id)" tabindex="0">
              <td><a [href]="'#/request/' + r.id"><strong>{{ r.public_id }}</strong></a></td>
              <td>{{ r.request_type_label }}</td>
              <td>{{ r.member_reference }}</td>
              <td class="stj-amount">{{ r.amount_formatted }}</td>
              <td><span [class]="statusClass(r)">{{ statusLabel(r) }}</span></td>
              <td>{{ formatDate(r.created_at) }}</td>
              <td>{{ r.created_by }}</td>
            </tr>
          } @empty {
            <tr><td colspan="7">No payment requests found.</td></tr>
          }
        } @else {
          <tr><td colspan="7">Loading…</td></tr>
        }
      </tbody>
    </table>

    @if (data(); as d) {
      @if (d.total > d.per_page) {
        <div class="tablenav bottom">
          <div class="tablenav-pages">
            <span class="displaying-num">{{ d.total }} items</span>
            <button class="button" [disabled]="d.page <= 1" (click)="load(d.page - 1)">‹ Previous</button>
            <span class="stj-muted"> Page {{ d.page }} of {{ pages(d) }} </span>
            <button class="button" [disabled]="d.page >= pages(d)" (click)="load(d.page + 1)">Next ›</button>
          </div>
        </div>
      }
    }
  `,
})
export class RequestListComponent implements OnInit {
  @Output() readonly open = new EventEmitter<number>();

  private readonly api = inject(ApiService);
  readonly data = signal<RequestList | null>(null);
  readonly error = signal('');

  readonly filters = [
    {value: '', label: 'All'},
    {value: 'active', label: 'Awaiting payment'},
    {value: 'paid', label: 'Paid'},
    {value: 'creating', label: 'Not confirmed'},
    {value: 'failed', label: 'Failed'},
    {value: 'cancelled', label: 'Cancelled'},
  ];
  status = '';
  search = '';

  readonly formatDate = formatDate;
  readonly statusLabel = statusLabel;
  readonly statusClass = statusClass;

  ngOnInit(): void {
    this.load(1);
  }

  setStatus(status: string): void {
    this.status = status;
    this.load(1);
  }

  load(page: number): void {
    this.error.set('');
    this.api.list(page, this.status, this.search.trim()).subscribe({
      next: d => this.data.set(d),
      error: e => {
        this.data.set({items: [], total: 0, page: 1, per_page: 25});
        this.error.set(e.message);
      },
    });
  }

  pages(d: RequestList): number {
    return Math.max(1, Math.ceil(d.total / d.per_page));
  }
}
