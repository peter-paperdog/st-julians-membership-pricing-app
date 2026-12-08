import {provideZoneChangeDetection} from '@angular/core';
import {bootstrapApplication} from '@angular/platform-browser';
import {provideHttpClient, withInterceptors, withXhr} from '@angular/common/http';
import {AppComponent} from './app/app.component';
import {wpNonceInterceptor} from './app/api.service';

bootstrapApplication(AppComponent, {
  providers: [provideZoneChangeDetection(), provideHttpClient(withXhr(), withInterceptors([wpNonceInterceptor]))],
}).catch(err => console.error(err));
