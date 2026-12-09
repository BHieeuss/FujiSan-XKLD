import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { AdminAuthService, AdminSession } from '../../services/admin-auth.service';
import { AdminToastService } from '../../services/admin-toast.service';
import {
  AdminOperationsStats,
  AdminStaffItem,
  AdminTaskItem,
  OperationsDashboardPayload,
} from './operations-center.models';
import { OperationsCenterComponent } from './operations-center.component';
import { OperationsCenterService } from './operations-center.service';

function toLocalIso(date: Date): string {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function shiftDate(base: Date, days: number): string {
  const copy = new Date(base.getFullYear(), base.getMonth(), base.getDate() + days);
  return toLocalIso(copy);
}

describe('OperationsCenterComponent', () => {
  let fixture: ComponentFixture<OperationsCenterComponent>;
  let component: OperationsCenterComponent;
  let opsServiceSpy: jasmine.SpyObj<OperationsCenterService>;
  let toastSpy: jasmine.SpyObj<AdminToastService>;
  let permissionSet: Set<string>;
  let dataScope: 'all' | 'department' | 'team' | 'assigned' | 'own';
  let sessionSignal: ReturnType<typeof signal<AdminSession | null>>;

  const today = new Date();
  const todayIso = toLocalIso(today);
  const yesterdayIso = shiftDate(today, -1);
  const tomorrowIso = shiftDate(today, 1);

  const sampleStaff: AdminStaffItem[] = [
    {
      id: 'usr-admin',
      username: 'admin',
      name: 'Quản trị viên',
      role: 'Quản trị cấp cao',
      department: 'Ban điều hành',
      email: 'admin@viejap.com',
      phone: '0900000001',
      avatarUrl: '',
      status: 'active',
      isActive: true,
      isSuperAdmin: true,
      createdAt: '2026-01-01T00:00:00Z',
    },
    {
      id: 'usr-lan',
      username: 'lan',
      name: 'Nguyễn Thị Lan',
      role: 'Nhân viên hồ sơ',
      department: 'Phòng Hồ sơ',
      email: 'lan@viejap.com',
      phone: '0900000002',
      avatarUrl: '',
      status: 'active',
      isActive: true,
      createdAt: '2026-02-01T00:00:00Z',
    },
    {
      id: 'usr-cu',
      username: 'nv_cu',
      name: 'Nhân viên đã nghỉ',
      role: 'Tư vấn viên',
      department: 'Phòng Tuyển dụng',
      email: 'cu@viejap.com',
      phone: '0900000003',
      avatarUrl: '',
      status: 'locked',
      isActive: false,
      createdAt: '2025-10-01T00:00:00Z',
    },
  ];

  const sampleTasks: AdminTaskItem[] = [
    {
      id: 'tsk-today',
      title: 'Kiểm tra hồ sơ học viên A',
      description: 'Đối chiếu CCCD và bằng cấp trong ngày',
      status: 'dang_thuc_hien',
      progressPercent: 50,
      startDate: todayIso,
      endDate: tomorrowIso,
      dueAt: tomorrowIso,
      isOverdue: false,
      targetType: '',
      targetId: '',
      targetName: '',
      targetUrl: '',
      assignedTo: 'usr-lan',
      assignedToName: 'Nguyễn Thị Lan',
      assignedUserIds: ['usr-lan'],
      assignees: [
        {
          id: 'usr-lan',
          username: 'lan',
          name: 'Nguyễn Thị Lan',
          role: 'Nhân viên hồ sơ',
          department: 'Phòng Hồ sơ',
          isActive: true,
        },
      ],
      assignedById: 'usr-admin',
      assignedBy: 'Quản trị viên',
      completedAt: null,
      createdAt: '2026-12-01T08:00:00+07:00',
      updatedAt: '2026-12-01T08:00:00+07:00',
    },
    {
      id: 'tsk-overdue',
      title: 'Hoàn thiện danh sách phỏng vấn đơn Toyota',
      description: 'Phân công nhân viên cũ từ trước',
      status: 'chua_thuc_hien',
      progressPercent: 0,
      startDate: shiftDate(today, -3),
      endDate: yesterdayIso,
      dueAt: yesterdayIso,
      isOverdue: true,
      targetType: '',
      targetId: '',
      targetName: '',
      targetUrl: '',
      assignedTo: 'usr-cu',
      assignedToName: 'Nhân viên đã nghỉ',
      assignedUserIds: ['usr-cu'],
      assignees: [
        {
          id: 'usr-cu',
          username: 'nv_cu',
          name: 'Nhân viên đã nghỉ',
          role: 'Tư vấn viên',
          isActive: false,
        },
      ],
      assignedById: 'usr-admin',
      assignedBy: 'Quản trị viên',
      completedAt: null,
      createdAt: '2026-11-28T08:00:00+07:00',
      updatedAt: '2026-11-28T08:00:00+07:00',
    },
    {
      id: 'tsk-done',
      title: 'Gửi lịch học khai giảng khóa K27',
      description: '',
      status: 'hoan_thanh',
      progressPercent: 100,
      startDate: todayIso,
      endDate: null,
      dueAt: todayIso,
      isOverdue: false,
      targetType: '',
      targetId: '',
      targetName: '',
      targetUrl: '',
      assignedTo: 'usr-admin',
      assignedToName: 'Quản trị viên',
      assignedUserIds: ['usr-admin', 'usr-lan'],
      assignees: [
        { id: 'usr-admin', username: 'admin', name: 'Quản trị viên', isActive: true },
        { id: 'usr-lan', username: 'lan', name: 'Nguyễn Thị Lan', isActive: true },
      ],
      assignedById: 'usr-admin',
      assignedBy: 'Quản trị viên',
      completedAt: '2026-12-02T10:00:00+07:00',
      createdAt: '2026-12-01T08:00:00+07:00',
      updatedAt: '2026-12-02T10:00:00+07:00',
    },
  ];

  function buildPayload(overrides: Partial<OperationsDashboardPayload> = {}): OperationsDashboardPayload {
    const stats: AdminOperationsStats = {
      unreadNotifications: 1,
      trashNotifications: 0,
      pendingProfiles: 0,
      needsSupplementProfiles: 0,
      activeOrders: 5,
      totalOrders: 5,
      totalStudents: 12,
      totalTasks: sampleTasks.length,
      notStartedTasks: 1,
      inProgressTasks: 1,
      completedTasks: 1,
      pendingTasks: 2,
      overdueTasks: 1,
      todayTasks: 2,
      lastUpdatedAt: '2026-12-09T09:00:00+07:00',
    };

    return {
      notifications: [
        {
          id: 'ntf-1',
          eventType: 'student_registered',
          category: 'students',
          title: 'Học viên mới nộp hồ sơ',
          message: 'Học viên Trần Văn B vừa hoàn tất hồ sơ trực tuyến.',
          actor: { id: 'system', name: 'Hệ thống', role: 'Tự động' },
          target: { type: 'student', id: 'HV-001', name: 'Trần Văn B', url: 'students' },
          priority: 'medium',
          isRead: false,
          createdAt: '2026-12-09T08:30:00+07:00',
        },
      ],
      total: 1,
      unreadCount: 1,
      trashCount: 0,
      view: 'inbox',
      stats,
      tasks: structuredClone(sampleTasks),
      activities: [],
      staff: structuredClone(sampleStaff),
      pendingProfiles: [],
      serverTime: '2026-12-09T09:00:00+07:00',
      ...overrides,
    };
  }

  beforeEach(async () => {
    permissionSet = new Set([
      'notifications.view',
      'notifications.mark_read',
      'notifications.delete',
      'tasks.view',
      'tasks.create',
      'tasks.assign',
      'tasks.manage',
      'tasks.update_progress',
      'tasks.delete',
      'audit.view',
    ]);
    dataScope = 'all';

    sessionSignal = signal<AdminSession | null>({
      authenticated: true,
      userId: 'usr-lan',
      username: 'lan',
      csrfToken: 'csrf-test',
    });

    opsServiceSpy = jasmine.createSpyObj<OperationsCenterService>('OperationsCenterService', [
      'getDashboardData',
      'checkUnread',
      'getStaffList',
      'createTask',
      'updateTask',
      'updateTaskProgress',
      'deleteTask',
      'markAsRead',
      'markMultipleAsRead',
      'markAsUnread',
      'markAllAsRead',
      'moveToTrash',
      'bulkTrash',
      'restoreFromTrash',
      'bulkRestore',
      'permanentDelete',
      'bulkPermanentDelete',
      'emptyTrash',
      'purgeExpiredTrash',
      'deleteNotification',
      'assignStaff',
      'getActivityLogs',
      'getTasks',
    ]);
    opsServiceSpy.getDashboardData.and.resolveTo(buildPayload());
    opsServiceSpy.getStaffList.and.resolveTo(structuredClone(sampleStaff));
    opsServiceSpy.checkUnread.and.resolveTo({
      unreadCount: 1,
      trashCount: 0,
      latest: [],
      timestamp: '2026-12-09T09:00:00+07:00',
    });

    toastSpy = jasmine.createSpyObj<AdminToastService>('AdminToastService', ['show']);

    const authStub = {
      session: sessionSignal,
      isSuperAdminUser: () => sessionSignal()?.username === 'admin',
      getDataScope: () => dataScope,
      hasPermission: (key: string) => permissionSet.has(key),
      hasAnyPermission: (keys: string[]) => keys.some((k) => permissionSet.has(k)),
    };

    await TestBed.configureTestingModule({
      imports: [OperationsCenterComponent],
      providers: [
        { provide: OperationsCenterService, useValue: opsServiceSpy },
        { provide: AdminToastService, useValue: toastSpy },
        { provide: AdminAuthService, useValue: authStub },
      ],
    }).compileComponents();

    spyOn(OperationsCenterComponent.prototype, 'startPolling').and.stub();

    fixture = TestBed.createComponent(OperationsCenterComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  afterEach(() => {
    fixture.destroy();
  });

  it('should land in workspace mode with task assignment above compact notifications', () => {
    expect(component.viewMode()).toBe('workspace');
    const root = fixture.nativeElement as HTMLElement;
    const taskPanel = root.querySelector('.task-workspace-panel');
    const notifPanel = root.querySelector('.compact-notifications-panel');

    expect(taskPanel).toBeTruthy();
    expect(notifPanel).toBeTruthy();
    // Verify task panel precedes compact notifications panel in document order
    const relation = taskPanel!.compareDocumentPosition(notifPanel!);
    expect(relation & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

    // Verify 4-column table puts Time first, drops standalone Assignees column, and places staff top-right of col-dates
    const headers = Array.from(root.querySelectorAll('.tasks-table thead th')).map((th) =>
      th.textContent?.trim()
    );
    expect(headers.length).toBe(4);
    expect(headers[0]).toContain('Thời gian');
    expect(headers[1]).toContain('Nội dung công việc');
    expect(root.querySelector('.tasks-table th.col-assignees')).toBeNull();

    const firstRowDateCell = root.querySelector('.tasks-table tbody tr.task-row td.col-dates');
    const assigneeBlock = firstRowDateCell?.querySelector('.date-cell-head .date-corner-assignees');
    const dateRangeEl = firstRowDateCell?.querySelector('.date-cell-head .date-range-text');
    expect(assigneeBlock?.querySelector('.staff-chip')).toBeTruthy();
    expect(dateRangeEl).toBeTruthy();
    expect((assigneeBlock!.compareDocumentPosition(dateRangeEl!) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0).toBeTrue();
  });

  it('should sort tasks from nearest time at the top down to farthest time', () => {
    const farPastIso = shiftDate(today, -37);
    const twoDaysAgoIso = shiftDate(today, -2);
    const nextWeekIso = shiftDate(today, 7);

    component.dashboard.set(
      buildPayload({
        tasks: [
          { ...sampleTasks[1], id: 'tsk-oct', startDate: farPastIso, endDate: farPastIso, dueAt: farPastIso },
          { ...sampleTasks[0], id: 'tsk-nextweek', startDate: nextWeekIso, endDate: nextWeekIso, dueAt: nextWeekIso },
          { ...sampleTasks[1], id: 'tsk-recent', startDate: twoDaysAgoIso, endDate: twoDaysAgoIso, dueAt: twoDaysAgoIso },
          { ...sampleTasks[0], id: 'tsk-now', startDate: todayIso, endDate: todayIso, dueAt: todayIso },
        ],
      })
    );

    expect(component.filteredTasks.map((t) => t.id)).toEqual([
      'tsk-now',
      'tsk-recent',
      'tsk-nextweek',
      'tsk-oct',
    ]);
  });

  it('should load real database staff dynamically and preserve inactive staff on existing tasks', async () => {
    // Active-only list excludes locked employee usr-cu
    expect(component.activeStaffOptions.map((s) => s.id)).toEqual(['usr-admin', 'usr-lan']);

    // Simulate newly created employee in DB appearing without code changes
    const updatedStaff: AdminStaffItem[] = [
      ...sampleStaff,
      {
        id: 'usr-new-01',
        username: 'minh_new',
        name: 'Phạm Minh Mới',
        role: 'Nhân viên kinh doanh',
        department: 'Phòng Nhật Bản',
        email: 'minh@viejap.com',
        phone: '0900000099',
        avatarUrl: '',
        status: 'active',
        isActive: true,
        createdAt: '2026-12-09T09:05:00Z',
      },
    ];
    opsServiceSpy.getStaffList.and.resolveTo(updatedStaff);

    await component.openCreateTaskModal();
    fixture.detectChanges();

    expect(component.activeStaffOptions.map((s) => s.id)).toContain('usr-new-01');
    expect(component.modalStaffPickerList.some((s) => s.id === 'usr-new-01')).toBeTrue();
    // Locked employee must NOT appear when creating a brand new task
    expect(component.modalStaffPickerList.some((s) => s.id === 'usr-cu')).toBeFalse();

    // When editing a historical task assigned to a locked employee, preserve that assignee
    const legacyTask = component.allTasks.find((t) => t.id === 'tsk-overdue')!;
    await component.openEditTaskModal(legacyTask);
    fixture.detectChanges();

    const preservedLocked = component.modalStaffPickerList.find((s) => s.id === 'usr-cu');
    expect(preservedLocked).toBeTruthy();
    expect(preservedLocked?.isSelected).toBeTrue();
    expect(preservedLocked?.isActive).toBeFalse();
  });

  it('should filter tasks by quick filters, staff, search query, day view and 7-day week view', () => {
    // Quick filter: overdue
    component.setTaskQuickFilter('overdue');
    expect(component.filteredTasks.map((t) => t.id)).toEqual(['tsk-overdue']);

    // Quick filter: hoan_thanh
    component.setTaskQuickFilter('hoan_thanh');
    expect(component.filteredTasks.map((t) => t.id)).toEqual(['tsk-done']);

    // Quick filter: today
    component.setTaskQuickFilter('today');
    expect(component.filteredTasks.map((t) => t.id)).toEqual(['tsk-today', 'tsk-done']);

    // Quick filter: reset and filter by "me" (usr-lan)
    component.resetTaskFilters();
    component.taskStaffFilter = 'me';
    component.onTaskFilterChange();
    expect(component.filteredTasks.map((t) => t.id)).toEqual(['tsk-today', 'tsk-done']);

    // Day view groups by employee
    component.resetTaskFilters();
    component.selectedDayDate = todayIso;
    component.setTaskScheduleView('day');
    const dayGroups = component.dayViewGroupedByStaff;
    const lanGroup = dayGroups.find((g) => g.staffId === 'usr-lan');
    expect(lanGroup).toBeTruthy();
    expect(lanGroup!.tasks.map((t) => t.id)).toContain('tsk-today');
    expect(lanGroup!.tasks.map((t) => t.id)).toContain('tsk-done');

    // Week view renders Monday to Sunday 7 columns and includes today's tasks in today's column
    component.setTaskScheduleView('week');
    const weekCols = component.weekViewColumns;
    expect(weekCols.length).toBe(7);
    expect(weekCols[0].dayName).toBe('Thứ 2');
    expect(weekCols[6].dayName).toBe('Chủ nhật');
    const todayCol = weekCols.find((c) => c.dateStr === todayIso);
    expect(todayCol).toBeTruthy();
    expect(todayCol!.tasks.map((t) => t.id)).toContain('tsk-today');
  });

  it('should validate task form fields and persist valid task creation/update', async () => {
    await component.openCreateTaskModal();
    component.taskForm.title = '   ';
    await component.submitTaskForm();
    expect(component.taskFormError).toContain('nội dung công việc');
    expect(opsServiceSpy.createTask).not.toHaveBeenCalled();

    component.taskForm.title = 'Chuẩn bị tài liệu phỏng vấn';
    component.taskForm.assignedUserIds = [];
    await component.submitTaskForm();
    expect(component.taskFormError).toContain('nhân viên');
    expect(opsServiceSpy.createTask).not.toHaveBeenCalled();

    component.taskForm.assignedUserIds = ['usr-lan'];
    component.taskForm.startDate = tomorrowIso;
    component.taskForm.endDate = todayIso;
    await component.submitTaskForm();
    expect(component.taskFormError).toContain('Ngày kết thúc');

    component.taskForm.endDate = '';
    opsServiceSpy.createTask.and.resolveTo({
      success: true,
      task: { ...sampleTasks[0], id: 'tsk-new', title: component.taskForm.title, endDate: null },
    });
    await component.submitTaskForm();
    expect(opsServiceSpy.createTask).toHaveBeenCalledWith(
      jasmine.objectContaining({
        title: 'Chuẩn bị tài liệu phỏng vấn',
        assignedUserIds: ['usr-lan'],
        startDate: tomorrowIso,
        endDate: null,
      })
    );
    expect(component.showTaskFormModal).toBeFalse();
  });

  it('should update task progress inline and sync completion status', async () => {
    const targetTask = component.allTasks.find((t) => t.id === 'tsk-today')!;
    opsServiceSpy.updateTaskProgress.and.resolveTo({
      success: true,
      task: {
        ...targetTask,
        progressPercent: 100,
        status: 'hoan_thanh',
        completedAt: '2026-12-09T10:00:00+07:00',
      },
    });

    await component.quickSetTaskProgress(targetTask, 100);

    expect(opsServiceSpy.updateTaskProgress).toHaveBeenCalledWith('tsk-today', {
      progressPercent: 100,
      status: 'hoan_thanh',
    });
    const updated = component.allTasks.find((t) => t.id === 'tsk-today')!;
    expect(updated.status).toBe('hoan_thanh');
    expect(updated.progressPercent).toBe(100);
  });

  it('should hide mutation buttons and guard inline progress when RBAC permissions are revoked', async () => {
    permissionSet = new Set(['notifications.view', 'tasks.view']);
    fixture.detectChanges();

    const root = fixture.nativeElement as HTMLElement;
    expect(root.querySelector('.btn-create-task')).toBeNull();
    expect(root.querySelector('.btn-tbl-act.act-danger')).toBeNull();

    const targetTask = component.allTasks[0];
    await component.quickSetTaskProgress(targetTask, 75);
    expect(opsServiceSpy.updateTaskProgress).not.toHaveBeenCalled();
    expect(toastSpy.show).toHaveBeenCalled();
  });

  it('should enforce assigned dataScope so staff only update tasks assigned to them', async () => {
    permissionSet = new Set(['notifications.view', 'tasks.view', 'tasks.update_progress']);
    dataScope = 'assigned';
    fixture.detectChanges();

    const myTask = component.allTasks.find((t) => t.id === 'tsk-today')!; // assigned to usr-lan
    const otherTask = component.allTasks.find((t) => t.id === 'tsk-overdue')!; // assigned only to usr-cu

    expect(component.canUpdateTaskProgress(myTask)).toBeTrue();
    expect(component.canUpdateTaskProgress(otherTask)).toBeFalse();

    await component.quickSetTaskProgress(otherTask, 40);
    expect(opsServiceSpy.updateTaskProgress).not.toHaveBeenCalled();
  });
});
