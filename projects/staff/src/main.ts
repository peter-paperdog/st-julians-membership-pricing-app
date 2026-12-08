import {bootstrapApplication} from '@angular/platform-browser';
import {provideHttpClient, withInterceptors} from '@angular/common/http';
import {AppComponent} from './app/app.component';
import {wpNonceInterceptor} from './app/api.service';

bootstrapApplication(AppComponent, {
  providers: [provideHttpClient(withInterceptors([wpNonceInterceptor]))],
}).catch(err => console.error(err));
