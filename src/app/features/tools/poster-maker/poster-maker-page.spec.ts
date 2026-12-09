import { TestBed } from '@angular/core/testing';
import { PosterMakerPage } from './poster-maker-page';

describe('PosterMakerPage', () => {
  it('should render the order image form and canvas', async () => {
    await TestBed.configureTestingModule({
      imports: [PosterMakerPage],
    }).compileComponents();

    const fixture = TestBed.createComponent(PosterMakerPage);
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    const canvas = compiled.querySelector('canvas');

    expect(compiled.querySelector('h1')?.textContent).toContain('Tạo đơn hàng tuyển dụng');
    expect(compiled.querySelectorAll('.form-panel').length).toBe(5);
    expect(compiled.querySelector('.btn-ai-launch')?.textContent).toContain('ĐỌC ĐƠN TỰ ĐỘNG');
    expect(canvas?.getAttribute('width')).toBe('1080');
    expect(canvas?.getAttribute('height')).toBe('1920');
  });

  it('should restore the default order content', async () => {
    await TestBed.configureTestingModule({
      imports: [PosterMakerPage],
    }).compileComponents();

    const fixture = TestBed.createComponent(PosterMakerPage);
    const component = fixture.componentInstance;
    component.data.title = 'Đơn đã sửa';

    component.resetPoster();

    expect(component.data.title).toBe('LINH KIỆN ĐIỆN TỬ');
    expect(component.data.registrationUrl).toContain('zalo.me');
  });

  it('should warn and block download/export when salary exceeds 40 characters', async () => {
    await TestBed.configureTestingModule({
      imports: [PosterMakerPage],
    }).compileComponents();

    const fixture = TestBed.createComponent(PosterMakerPage);
    const component = fixture.componentInstance;

    component.data.salary = 'Lương cơ bản: 1.049 yên/giờ';
    fixture.detectChanges();
    expect(component.salaryValidation.valid).toBeTrue();
    expect(component.canDownloadPoster()).toBeTrue();
    expect((fixture.nativeElement as HTMLElement).querySelector('.field-limit-alert')).toBeNull();

    component.data.salary = 'Lương cơ bản: 192.000 yên/tháng + thực lĩnh ~145.000 yên';
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    const alertBox = compiled.querySelector('.field-limit-alert');
    expect(component.salaryValidation.valid).toBeFalse();
    expect(component.canDownloadPoster()).toBeFalse();
    expect(alertBox?.textContent).toContain('tối ưu nội dung');

    await component.downloadPoster('png');
    expect(component.renderError).toContain('tối ưu nội dung');

    component.renderError = '';
    await component.exportToJobOrder();
    expect(component.renderError).toContain('tối ưu nội dung');
  });
});
