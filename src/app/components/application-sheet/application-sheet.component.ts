import {ChangeDetectionStrategy, Component, Input} from '@angular/core';
import {Application} from '../../models/application';
import {AppConfig} from '../../app-config';

/**
 * The completed application as a sheet of paper, following the club's printed form: on screen it shows what
 * will print, and in print it is the only thing on the page (the app shell hides its header and footer).
 */
@Component({
  selector: 'app-application-sheet',
  templateUrl: './application-sheet.component.html',
  styleUrl: './application-sheet.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  standalone: false
})
export class ApplicationSheetComponent {
  @Input({required: true}) application!: Application;
  readonly config = AppConfig;
}
