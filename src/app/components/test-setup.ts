import { ActivatedRoute, convertToParamMap, Params } from '@angular/router';
import { provideRouter, RouterLink } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { ReactiveFormsModule } from '@angular/forms';
import { MatButton } from '@angular/material/button';
import { MatCard } from '@angular/material/card';
import { MatCheckbox } from '@angular/material/checkbox';
import { MatError, MatFormField, MatHint, MatLabel } from '@angular/material/form-field';
import { MatInput } from '@angular/material/input';
import { MatOption, MatSelect } from '@angular/material/select';
import { of } from 'rxjs';
import { CurrencyFormatterPipe } from '../currency-formatter.pipe';

/** What the pricing app's page components need in a TestBed: forms, Material, HTTP (mocked) and a route. */
export function pageTestModule(component: unknown, route: { data?: Params; queryParams?: Params } = {}, declarations: unknown[] = []) {
  const queryParams = route.queryParams ?? {};
  return {
    declarations: [component as never, CurrencyFormatterPipe, ...declarations as never[]],
    imports: [ReactiveFormsModule, RouterLink, MatButton, MatCard, MatCheckbox, MatError, MatFormField, MatHint, MatLabel, MatInput, MatOption, MatSelect],
    providers: [
      provideRouter([]),
      provideHttpClient(),
      provideHttpClientTesting(),
      {
        provide: ActivatedRoute,
        useValue: {data: of(route.data ?? {}), queryParams: of(queryParams), snapshot: {queryParamMap: convertToParamMap(queryParams)}},
      },
    ],
  };
}
