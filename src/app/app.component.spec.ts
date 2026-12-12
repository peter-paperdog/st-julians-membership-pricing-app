import { TestBed } from '@angular/core/testing';
import { provideRouter, RouterOutlet } from '@angular/router';
import { AppComponent } from './app.component';
import { TitleService } from './services/title.service';

describe('AppComponent', () => {
  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [RouterOutlet],
      declarations: [AppComponent],
      providers: [provideRouter([])],
    }).compileComponents();
  });

  it('shows the page title from the TitleService in the header', () => {
    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();
    const heading = () => (fixture.nativeElement as HTMLElement).querySelector('h1')?.textContent;
    expect(heading()).toBe('Pricing Calculator');

    TestBed.inject(TitleService).changeTitle('Membership Application');
    fixture.detectChanges();
    expect(heading()).toBe('Membership Application');
  });
});
