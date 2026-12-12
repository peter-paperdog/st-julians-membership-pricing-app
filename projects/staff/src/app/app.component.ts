import {Component, NgZone, OnDestroy, OnInit, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {ApiService} from './api.service';
import {StaffConfig} from './models';
import {RequestListComponent} from './request-list.component';
import {Created, NewRequestComponent} from './new-request.component';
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
    @if (config()?.provider?.mode === 'live') {
      <span class="stj-badge stj-badge--live" style="margin-left: 8px; vertical-align: middle">Live payments</span>
    }
    <hr class="wp-header-end">
    @if (config(); as c) {
      <nav class="nav-tab-wrapper stj-tabs" aria-label="Payment links">
        <a href="#/" class="nav-tab" [class.nav-tab-active]="route().view === 'list' || route().view === 'detail'"
           [attr.aria-current]="route().view === 'list' ? 'page' : null">Payment requests</a>
        @if (c.can_manage && c.provider) {
          <a href="#/new" class="nav-tab" [class.nav-tab-active]="route().view === 'new'"
             [attr.aria-current]="route().view === 'new' ? 'page' : null">+ New payment request</a>
        }
        <a href="#/report" class="nav-tab" [class.nav-tab-active]="route().view === 'report'"
           [attr.aria-current]="route().view === 'report' ? 'page' : null">Report</a>
      </nav>
    }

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
          <p><strong>Test mode:</strong> links created here take test payments only. No real money is collected.</p>
        </div>
      }

      @switch (route().view) {
        @case ('new') {
          <stj-new-request [config]="c" (created)="justCreated($event)" (cancelled)="go('#/')"/>
        }
        @case ('report') {
          <stj-report [config]="c"/>
        }
        @case ('detail') {
          <stj-request-detail [id]="detailId()" [config]="c" [created]="created()" (back)="go('#/')" (open)="go('#/request/' + $event)"/>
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
  /** The request just created, so its page can say what happened (link emailed or not). */
  readonly created = signal<Created | null>(null);

  private readonly onHash = () => this.zone.run(() => {
    const route = parseHash(location.hash);
    if (route.view !== 'detail' || route.id !== this.created()?.id) {
      this.created.set(null);
    }
    this.route.set(route);
    // The clicked tab or link keeps focus (and its ring) otherwise, though the page below has changed.
    (document.activeElement as HTMLElement | null)?.blur?.();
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

  justCreated(c: Created): void {
    this.created.set(c);
    this.go('#/request/' + c.id);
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
