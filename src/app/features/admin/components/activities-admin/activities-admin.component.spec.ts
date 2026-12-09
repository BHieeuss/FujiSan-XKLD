import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { AdminAuthService, AdminSession } from '../../services/admin-auth.service';
import { AdminToastService } from '../../services/admin-toast.service';
import { ActivitiesAdminComponent } from './activities-admin.component';
import { ActivitiesAdminService } from './activities-admin.service';

describe('ActivitiesAdminComponent (Responsive & Designer Controls)', () => {
  const sampleActivity = {
    id: 'act-1',
    code: 'HD-001',
    title: 'Hội thảo định hướng học viên tháng 12',
    slug: 'hoi-thao-thang-12',
    category: 'event',
    categoryName: 'Sự kiện',
    level: 'featured' as const,
    status: 'published' as const,
    coverImage: 'assets/images/logo.png',
    summary: 'Tóm tắt hoạt động',
    eventDate: '2026-12-09',
    location: 'Trà Vinh',
    organizer: 'VieJap',
    hotBadge: { enabled: false, expiresAt: '', title: '' },
    displayConfig: { positions: ['latest' as const] },
    blocks: [],
    createdAt: '2026-12-09',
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

    const serviceMock = {
      getCategories: jasmine.createSpy('getCategories').and.returnValue(
        of({ categories: [{ id: 'event', name: 'Sự kiện' }] }),
      ),
      getTemplates: jasmine.createSpy('getTemplates').and.returnValue(of({ templates: [] })),
      listActivities: jasmine.createSpy('listActivities').and.returnValue(
        of({
          items: [sampleActivity],
          total: 1,
          counts: {
            all: 1,
            draft: 0,
            pending: 0,
            approved: 0,
            published: 1,
            scheduled: 0,
            archived: 0,
            hot: 0,
            featured: 1,
            special: 0,
          },
        }),
      ),
    };

    return TestBed.configureTestingModule({
      imports: [ActivitiesAdminComponent],
      providers: [
        { provide: AdminAuthService, useValue: authMock },
        { provide: AdminToastService, useValue: toastMock },
        { provide: ActivitiesAdminService, useValue: serviceMock },
      ],
    })
      .compileComponents()
      .then(() => {
        const fixture = TestBed.createComponent(ActivitiesAdminComponent);
        fixture.detectChanges();
        return { fixture, component: fixture.componentInstance, toastMock };
      });
  }

  it('should render accessible filter controls and mobile data-label table cells in list view', async () => {
    const { fixture } = await setupComponent();
    const compiled = fixture.nativeElement as HTMLElement;

    const filterSelects = compiled.querySelectorAll('.filter-group .filter-select');
    expect(filterSelects.length).toBe(4);
    filterSelects.forEach((select) => {
      expect(select.getAttribute('aria-label')).toBeTruthy();
    });

    const row = compiled.querySelector('tbody tr.activity-row');
    expect(row).toBeTruthy();
    expect(row?.querySelector('td.col-status')?.getAttribute('data-label')).toBe('Trạng thái');
    expect(row?.querySelector('td.col-actions')?.getAttribute('data-label')).toBe('Thao tác');
  });

  it('should render responsive pane switcher and switch to preview when selecting preview device', async () => {
    const { fixture, component } = await setupComponent();

    component.openCreate();
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(component.mobileDesignerPane).toBe('editor');
    expect(compiled.querySelector('.mobile-pane-switcher')).toBeTruthy();
    expect(compiled.querySelectorAll('.editor-tabs .editor-tab').length).toBe(4);
    expect(compiled.querySelector('.designer-preview-panel')?.classList.contains('pane-hidden')).toBeTrue();

    component.setPreviewDevice('mobile');
    fixture.detectChanges();

    expect(component.previewDevice).toBe('mobile');
    expect(component.mobileDesignerPane).toBe('preview');
    expect(compiled.querySelector('.designer-editor-panel')?.classList.contains('pane-hidden')).toBeTrue();
    expect(compiled.querySelector('.preview-device-frame')?.classList.contains('frame-mobile')).toBeTrue();
  });

  it('should return to editor meta tab if publish validation fails on missing title', async () => {
    const { fixture, component, toastMock } = await setupComponent();

    component.openCreate();
    component.activityForm.title = '   ';
    component.mobileDesignerPane = 'preview';
    component.saveAndPublish();
    fixture.detectChanges();

    expect(toastMock.warning).toHaveBeenCalled();
    expect(component.activeDesignerTab).toBe('meta');
    expect(component.mobileDesignerPane).toBe('editor');
  });

  it('should default titleColor to black (#0f172a), omit title color picker, and mirror detail page header above cover hero', async () => {
    const { fixture, component } = await setupComponent();

    component.openCreate();
    fixture.detectChanges();

    expect(component.activityForm.titleColor).toBe('#0f172a');

    component.activeDesignerTab = 'meta';
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.textContent).not.toContain('Màu tiêu đề bìa');
    expect(compiled.querySelector('.mock-cover-overlay')).toBeNull();

    const header = compiled.querySelector('.mock-article-header');
    const titleEl = compiled.querySelector('.mock-article-title');
    const coverHero = compiled.querySelector('.mock-cover-hero');
    expect(header).toBeTruthy();
    expect(titleEl).toBeTruthy();
    expect(coverHero).toBeTruthy();

    const mockScreenHtml = compiled.querySelector('.preview-mock-screen')?.innerHTML || '';
    expect(mockScreenHtml.indexOf('mock-article-header')).toBeLessThan(
      mockScreenHtml.indexOf('mock-cover-hero'),
    );
  });
});
