import { TestBed } from '@angular/core/testing';
import { ApplicationFormComponent } from './application-form.component';
import { TitleService } from '../../services/title.service';
import { pageTestModule } from '../test-setup';

describe('ApplicationFormComponent', () => {
  it('sets the page title and rebuilds the membership from the query params', async () => {
    await TestBed.configureTestingModule(pageTestModule(ApplicationFormComponent, {
      data: {title: 'Membership Application'},
      // Nobody in the household: the member sections of the form are unfinished (see CLAUDE.md) and do not render yet.
      queryParams: {membership_type: 'social', adults: '0', seniors: '0', children: '0', postcode: 'TN156AA', distance: '3.2', pastMember: 'false'},
    })).compileComponents();

    const fixture = TestBed.createComponent(ApplicationFormComponent);
    fixture.detectChanges();

    let title = '';
    TestBed.inject(TitleService).currentTitle.subscribe(t => title = t);
    expect(title).toBe('Membership Application');
    expect(fixture.componentInstance.membership).toEqual(expect.objectContaining({postcode: 'TN156AA', distance: 3.2, adults: 0, seniors: 0}));
  });
});
