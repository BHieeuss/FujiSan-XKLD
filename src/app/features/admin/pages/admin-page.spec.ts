import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { AdminAuthService, AdminSession } from '../services/admin-auth.service';
import { AdminPage } from './admin-page';

describe('AdminPage', () => {
  const sidebarKey = 'viejap_admin_sidebar_collapsed';

  beforeEach(() => {
    window.localStorage.removeItem(sidebarKey);
  });

  afterEach(() => {
    window.localStorage.removeItem(sidebarKey);
  });

  function setupPage() {
    const session = signal<AdminSession | null>({
      authenticated: true,
      username: 'admin',
      csrfToken: 'csrf-token',
    });
    const auth = {
      session,
      logout: jasmine.createSpy().and.resolveTo(undefined),
      changePassword: jasmine.createSpy().and.resolveTo(undefined),
      isSuperAdminUser: jasmine.createSpy().and.returnValue(true),
      hasPermission: jasmine.createSpy().and.returnValue(true),
      hasAnyPermission: jasmine.createSpy().and.returnValue(true),
    };

    return TestBed.configureTestingModule({
      imports: [AdminPage],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: AdminAuthService, useValue: auth },
      ],
    })
      .compileComponents()
      .then(() => {
        const fixture = TestBed.createComponent(AdminPage);
        fixture.detectChanges();
        return { fixture, component: fixture.componentInstance };
      });
  }

  it('should render the admin page and switch to poster maker section', async () => {
    const { fixture, component } = await setupPage();

    expect(fixture.nativeElement.querySelector('.signed-in-user')?.textContent).toContain('admin');

    // Switch to poster section
    component.selectSection('poster');
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.querySelector('app-poster-maker-page')).toBeTruthy();
  });

  it('should keep sidebar items scrollable inside the panel without leaking and allow collapsing/reopening to the left', async () => {
    const { fixture, component } = await setupPage();
    const compiled = fixture.nativeElement as HTMLElement;

    const layout = compiled.querySelector('.admin-layout') as HTMLElement;
    const aside = compiled.querySelector('#admin-sidebar-nav') as HTMLElement;
    const topbarToggle = compiled.querySelector('.btn-sidebar-toggle') as HTMLButtonElement;
    const innerCollapseBtn = compiled.querySelector('.btn-collapse-sidebar') as HTMLButtonElement;

    expect(layout).toBeTruthy();
    expect(aside).toBeTruthy();
    expect(topbarToggle).toBeTruthy();
    expect(innerCollapseBtn).toBeTruthy();

    expect(component.isSidebarCollapsed).toBeFalse();
    expect(layout.classList.contains('sidebar-collapsed')).toBeFalse();
    expect(topbarToggle.getAttribute('aria-expanded')).toBe('true');
    expect(aside.getAttribute('aria-hidden')).toBe('false');
    expect(aside.hasAttribute('inert')).toBeFalse();

    const computedNav = window.getComputedStyle(aside);
    if (window.innerWidth >= 992) {
      expect(computedNav.overflowY).toBe('auto');
      expect(computedNav.overflowX).toBe('hidden');
    } else {
      expect(computedNav.overflowX).toBe('auto');
    }

    // Collapse using sidebar's own left collapse control
    innerCollapseBtn.click();
    fixture.detectChanges();

    expect(component.isSidebarCollapsed).toBeTrue();
    expect(layout.classList.contains('sidebar-collapsed')).toBeTrue();
    expect(topbarToggle.getAttribute('aria-expanded')).toBe('false');
    expect(topbarToggle.classList.contains('is-collapsed')).toBeTrue();
    expect(topbarToggle.textContent).toContain('Mở menu');
    expect(aside.getAttribute('aria-hidden')).toBe('true');
    expect(aside.hasAttribute('inert')).toBeTrue();
    expect(window.localStorage.getItem(sidebarKey)).toBe('true');

    // Reopen using topbar toggle button when needed
    topbarToggle.click();
    fixture.detectChanges();

    expect(component.isSidebarCollapsed).toBeFalse();
    expect(layout.classList.contains('sidebar-collapsed')).toBeFalse();
    expect(topbarToggle.getAttribute('aria-expanded')).toBe('true');
    expect(topbarToggle.textContent).toContain('Ẩn menu');
    expect(aside.getAttribute('aria-hidden')).toBe('false');
    expect(aside.hasAttribute('inert')).toBeFalse();
    expect(window.localStorage.getItem(sidebarKey)).toBe('false');
  });
});
