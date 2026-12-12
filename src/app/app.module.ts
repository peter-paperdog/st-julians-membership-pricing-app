import {NgModule} from '@angular/core';
import {BrowserModule} from '@angular/platform-browser';

import {AppRoutingModule} from './app-routing.module';
import {AppComponent} from './app.component';
import {provideAnimationsAsync} from '@angular/platform-browser/animations/async';
import {MatCard} from "@angular/material/card";
import {MatError, MatFormField, MatHint, MatLabel} from "@angular/material/form-field";
import {MatRadioButton, MatRadioGroup} from "@angular/material/radio";
import {MatOption} from "@angular/material/autocomplete";
import {MatSelect} from "@angular/material/select";
import {MatButton} from "@angular/material/button";
import {MatInput} from "@angular/material/input";
import {MatCheckbox} from "@angular/material/checkbox";
import {ReactiveFormsModule} from "@angular/forms";
import {provideHttpClient, withInterceptorsFromDi, withXhr} from "@angular/common/http";
import { CurrencyFormatterPipe } from './currency-formatter.pipe';
import { PrecalculationComponent } from './components/precalculation/precalculation.component';
import {ApplicationFormComponent} from "./components/application-form/application-form.component";
import {ApplicationSheetComponent} from "./components/application-sheet/application-sheet.component";

@NgModule({
  declarations: [
    AppComponent,
    CurrencyFormatterPipe,
    PrecalculationComponent,
    ApplicationFormComponent,
    ApplicationSheetComponent
  ],
  imports: [
    AppRoutingModule,
    MatCard,
    MatLabel,
    MatFormField,
    MatRadioButton,
    MatRadioGroup,
    MatOption,
    MatSelect,
    BrowserModule,
    MatButton,
    MatInput,
    MatHint,
    MatError,
    MatCheckbox,
    ReactiveFormsModule
  ],
  providers: [
    provideAnimationsAsync(),
    provideHttpClient(withXhr(), withInterceptorsFromDi())
  ],
  bootstrap: [AppComponent]
})
export class AppModule {
}
