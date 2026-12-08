import {Component, NgZone, OnDestroy, OnInit, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {ApiService} from './api.service';
import {StaffConfig} from './models';
import {RequestListComponent} from './request-list.component';
import {NewRequestComponent} from './new-request.component';
import {RequestDetailComponent} from './request-detail.component';
import {ReportComponent} from './report.component';
import {DashboardComponent} from './dashboard.component';

type Route = {view: 'list'} | {view: 'new'} | {view: 'report'} | {view: 'detail'; id: number};

/** Parses the admin page's hash: #/ (list), #/new, #/report, #/request/12. Keeps the WP admin URL untouched. */
function parseHash(hash: string): Route {
  const m = /^#\/request\/(\d+)$/.exec(hash);
  if (m) {
    return {view: 'detail', id: Number(m[1])};
  }
  if (hash === '#/new') {
    return {view: 'new'};
  }
  return hash === '#/report' ? {view: 'report'} : {view: 'list'};
}

@Component({
  selector: 'stj-payment-links-root',
  imports: [RequestListComponent, NewRequestComponent, RequestDetailComponent, ReportComponent, DashboardComponent],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    <h1 class="wp-heading-inline">Payment links</h1>
    @if (config()?.can_manage && config()?.provider && route().view !== 'new') {
      <a class="page-title-action" href="#/new">New payment request</a>
    }
    @if (config() && route().view !== 'report') {
      <a class="page-title-action" href="#/report">Report</a>
    }
    @if (config()?.provider; as p) {
      <span class="stj-badge" [class.stj-badge--test]="p.mode === 'test'" [class.stj-badge--live]="p.mode === 'live'"
            style="margin-left: 8px; vertical-align: middle">
        {{ p.label }} · {{ p.mode === 'live' ? 'LIVE payments' : 'test mode' }}
      </span>
    }
    <hr class="wp-header-end">

    @if (loadError()) {
      <div class="notice notice-error"><p>{{ loadError() }}</p></div>
    }
    @if (config(); as c) {
      @if (!c.provider) {
        <div class="notice notice-error">
          <p><strong>No payment provider is configured, so no new links can be created.</strong>
            {{ c.provider_error }} Please contact the website administrator.</p>
        </div>
      } @else if (c.provider.mode === 'test') {
        <div class="notice notice-warning">
          <p>Test mode: links created here take test payments only. No real money is collected.</p>
        </div>
      }

      @switch (route().view) {
        @case ('new') {
          <stj-new-request [config]="c" (created)="go('#/request/' + $event)" (cancelled)="go('#/')"/>
        }
        @case ('report') {
          <stj-report [config]="c"/>
        }
        @case ('detail') {
          <stj-request-detail [id]="detailId()" [config]="c" (back)="go('#/')" (open)="go('#/request/' + $event)"/>
        }
        @default {
          <stj-dashboard (open)="go('#/request/' + $event)"/>
          <stj-request-list (open)="go('#/request/' + $event)"/>
        }
      }
    } @else if (!loadError()) {
      <p>Loading…</p>
    }
  `,
})
export class AppComponent implements OnInit, OnDestroy {
  private readonly api = inject(ApiService);
  private readonly zone = inject(NgZone);

  readonly config = signal<StaffConfig | null>(null);
  readonly loadError = signal('');
  readonly route = signal<Route>(parseHash(location.hash));

  private readonly onHash = () => this.zone.run(() => {
    this.route.set(parseHash(location.hash));
    window.scrollTo(0, 0);
  });

  ngOnInit(): void {
    window.addEventListener('hashchange', this.onHash);
    this.api.config().subscribe({
      next: c => this.config.set(c),
      error: e => this.loadError.set(e.message),
    });
  }

  ngOnDestroy(): void {
    window.removeEventListener('hashchange', this.onHash);
  }

  detailId(): number {
    const r = this.route();
    return r.view === 'detail' ? r.id : 0;
  }

  go(hash: string): void {
    if (location.hash === hash) {
      this.onHash();
    } else {
      location.hash = hash;
    }
  }
}
