import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { AdminAuthService, AdminSession } from '../../services/admin-auth.service';
import { AdminToastService } from '../../services/admin-toast.service';
import { EventsAdminComponent } from './events-admin.component';
import { EVENT_FIELD_GUIDES } from './events-admin.guides';
import { EventsResponse } from './events-admin.models';
import { EventsAdminService } from './events-admin.service';

describe('EventsAdminComponent (Data Entry Focused Designer & Inline Field Guides)', () => {
  const sampleResponse: EventsResponse = {
    items: [],
    total: 0,
    page: 1,
    limit: 10,
    totalPages: 1,
    stats: {
      total: 0,
      published: 0,
      scheduled: 0,
      paused: 0,
      ended: 0,
      draft: 0,
      totalViews: 0,
      totalClicks: 0,
    },
    categories: [
      { id: 'viejap_activity', name: 'Hoạt động VieJap', icon: 'fas fa-globe', color: '#2563eb' },
      { id: 'seminar', name: 'Hội thảo', icon: 'fas fa-bullhorn', color: '#0284c7' },
    ],
  };

  function setupComponent() {
    const authMock = {
      session: signal<AdminSession | null>({
        authenticated: true,
        username: 'admin',
        csrfToken: 'csrf',
      }),
      hasPermission: jasmine.createSpy('hasPermission').and.returnValue(true),
      hasAnyPermission: jasmine.createSpy('hasAnyPermission').and.returnValue(true),
    };

    const toastMock = {
      success: jasmine.createSpy('success'),
      error: jasmine.createSpy('error'),
      warning: jasmine.createSpy('warning'),
      info: jasmine.createSpy('info'),
    };

    const eventsServiceMock = {
      listEvents: jasmine.createSpy('listEvents').and.returnValue(of(sampleResponse)),
      createEvent: jasmine.createSpy('createEvent').and.returnValue(
        of({ message: 'Tạo sự kiện thành công', event: { id: 'ev-1' } }),
      ),
      updateEvent: jasmine.createSpy('updateEvent').and.returnValue(
        of({ message: 'Cập nhật thành công', event: { id: 'ev-1' } }),
      ),
      deleteEvent: jasmine.createSpy('deleteEvent').and.returnValue(of({ message: 'Đã xóa' })),
      duplicateEvent: jasmine.createSpy('duplicateEvent').and.returnValue(
        of({ message: 'Đã nhân bản', event: { id: 'ev-2' } }),
      ),
      publishEvent: jasmine.createSpy('publishEvent').and.returnValue(of({ message: 'Đã đăng' })),
      pauseEvent: jasmine.createSpy('pauseEvent').and.returnValue(of({ message: 'Đã tạm dừng' })),
      uploadImage: jasmine.createSpy('uploadImage').and.returnValue(
        of({ url: '/uploads/events/cover.jpg' }),
      ),
    };

    return TestBed.configureTestingModule({
      imports: [EventsAdminComponent],
      providers: [
        { provide: AdminAuthService, useValue: authMock },
        { provide: AdminToastService, useValue: toastMock },
        { provide: EventsAdminService, useValue: eventsServiceMock },
      ],
    })
      .compileComponents()
      .then(() => {
        const fixture = TestBed.createComponent(EventsAdminComponent);
        fixture.detectChanges();
        return { fixture, component: fixture.componentInstance, toastMock, eventsServiceMock };
      });
  }

  it('should render full-width data entry designer without live preview panel or device switcher', async () => {
    const { fixture, component } = await setupComponent();

    component.openCreateModal();
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(component.isEditorOpen).toBeTrue();
    expect(compiled.querySelector('.designer-editor-panel')).toBeTruthy();
    expect(compiled.querySelectorAll('.editor-tabs .editor-tab').length).toBe(4);
    expect(compiled.querySelector('.designer-preview-panel')).toBeNull();
    expect(compiled.querySelector('.topbar-center')).toBeNull();
    expect(compiled.querySelector('.device-switch')).toBeNull();
    expect(compiled.textContent).not.toContain('Mô phỏng hiển thị trực tiếp');
    expect(compiled.textContent).not.toContain('Định dạng xem:');
  });

  it('should toggle per-field (!) instruction boxes and expand/collapse all guides', async () => {
    const { fixture, component } = await setupComponent();

    component.openCreateModal();
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.querySelectorAll('.field-help-btn').length).toBeGreaterThan(0);
    expect(compiled.querySelectorAll('.field-guide-box').length).toBe(0);

    const firstHelpBtn = compiled.querySelector('.field-help-btn') as HTMLButtonElement;
    expect(firstHelpBtn.getAttribute('aria-expanded')).toBe('false');

    firstHelpBtn.click();
    fixture.detectChanges();

    expect(component.isGuideOpen('title')).toBeTrue();
    expect(firstHelpBtn.getAttribute('aria-expanded')).toBe('true');
    const guideBox = compiled.querySelector('.field-guide-box');
    expect(guideBox).toBeTruthy();
    expect(guideBox?.textContent).toContain(EVENT_FIELD_GUIDES['title'].purpose);
    expect(guideBox?.textContent).toContain(EVENT_FIELD_GUIDES['title'].example!);

    component.toggleAllGuides();
    fixture.detectChanges();

    expect(component.showAllGuides).toBeTrue();
    for (const key of Object.keys(EVENT_FIELD_GUIDES)) {
      expect(component.isGuideOpen(key)).toBeTrue();
    }
    expect(compiled.querySelectorAll('.field-guide-box').length).toBeGreaterThan(1);

    component.toggleAllGuides();
    fixture.detectChanges();

    expect(component.showAllGuides).toBeFalse();
    for (const key of Object.keys(EVENT_FIELD_GUIDES)) {
      expect(component.isGuideOpen(key)).toBeFalse();
    }
    expect(compiled.querySelectorAll('.field-guide-box').length).toBe(0);
  });

  it('should provide accessible labels on select controls and inline guides across all 4 steps', async () => {
    const { fixture, component } = await setupComponent();

    component.openCreateModal();
    component.toggleAllGuides();

    for (const tab of ['basic', 'formats', 'cta', 'schedule'] as const) {
      component.goToTab(tab);
      fixture.detectChanges();

      const compiled = fixture.nativeElement as HTMLElement;
      expect(compiled.querySelectorAll('.field-help-btn').length).toBeGreaterThan(0);
      expect(compiled.querySelectorAll('.field-guide-box').length).toBeGreaterThan(0);

      const selects = compiled.querySelectorAll('.designer-editor-panel select');
      selects.forEach((select) => {
        expect(select.getAttribute('aria-label')).toBeTruthy();
      });
    }
  });

  it('should prevent saving without title and alert user', async () => {
    const { fixture, component, toastMock, eventsServiceMock } = await setupComponent();

    component.openCreateModal();
    component.formEvent.title = '   ';
    component.saveEvent('published');
    fixture.detectChanges();

    expect(toastMock.error).toHaveBeenCalled();
    expect(eventsServiceMock.createEvent).not.toHaveBeenCalled();
  });
});
