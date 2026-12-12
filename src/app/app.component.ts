import {Component, ChangeDetectionStrategy, signal} from '@angular/core';
import {TitleService} from "./services/title.service";

@Component({
  selector: 'app-root',
  templateUrl: './app.component.html',
  styleUrl: './app.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  standalone: false
})
export class AppComponent {
  /**
   * A signal, because the routed page sets the title in its ngOnInit, while the header has already been
   * checked: Angular re-checks a view whose signal changed, where a plain field would give NG0100.
   */
  readonly title = signal('');

  constructor(titleService: TitleService) {
    titleService.currentTitle.subscribe(title => this.title.set(title));
  }
}
