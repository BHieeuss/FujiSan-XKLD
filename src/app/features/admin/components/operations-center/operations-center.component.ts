import { CommonModule } from '@angular/common';
import { Component, EventEmitter, OnDestroy, OnInit, Output, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AdminAuthService } from '../../services/admin-auth.service';
import { AdminToastService } from '../../services/admin-toast.service';
import { AdminPaginationComponent } from '../shared/admin-pagination/admin-pagination.component';
import {
  AdminActivityLogItem,
  AdminNotificationItem,
  AdminStaffItem,
  AdminTaskItem,
  NotificationCategory,
  NotificationPriority,
  OperationsDashboardPayload,
  TaskAssignee,
  TaskStatus,
} from './operations-center.models';
import { OperationsCenterService } from './operations-center.service';

export type TaskScheduleView = 'list' | 'day' | 'week';
export type TaskQuickFilter =
  | 'all'
  | 'today'
  | 'this_week'
  | 'incomplete'
  | 'hoan_thanh'
  | 'overdue';

export interface WeekDayColumn {
  dateStr: string;
  dayName: string;
  dateLabel: string;
  isToday: boolean;
  tasks: AdminTaskItem[];
}

export interface DayStaffGroup {
  staffId: string;
  staffName: string;
  isActive: boolean;
  tasks: AdminTaskItem[];
}

@Component({
  selector: 'app-operations-center',
  standalone: true,
  imports: [CommonModule, FormsModule, AdminPaginationComponent],
  templateUrl: './operations-center.component.html',
  styleUrls: ['./operations-center.component.scss'],
})
export class OperationsCenterComponent implements OnInit, OnDestroy {
  private readonly opsService = inject(OperationsCenterService);
  private readonly toast = inject(AdminToastService);
  readonly auth = inject(AdminAuthService);

  @Output() navigateSection = new EventEmitter<{ section: string; id?: string }>();

  dashboard = signal<OperationsDashboardPayload | null>(null);
  staffList = signal<AdminStaffItem[]>([]);
  staffLoadError = signal<string>('');
  loadingStaff = signal<boolean>(false);

  loading = signal<boolean>(true);
  refreshing = signal<boolean>(false);

  // Chế độ điều hướng tổng thể (mặc định mở 'workspace': Phân công việc đầu trang + Thông báo gọn bên dưới)
  viewMode = signal<'workspace' | 'feed' | 'trash' | 'detail' | 'pending_profiles' | 'audit_logs'>(
    'workspace'
  );
  selectedNotification = signal<AdminNotificationItem | null>(null);
  notificationsCollapsed = signal<boolean>(false);
  compactNotifCategory: NotificationCategory | 'all' | 'unread' = 'all';

  // Multi-select batch actions cho thông báo
  selectedNotificationIds = signal<Set<string>>(new Set<string>());

  // Pagination
  feedPage = 1;
  trashPage = 1;
  tasksPage = 1;
  profilesPage = 1;
  activitiesPage = 1;
  readonly pageSize = 10;

  // Task Workspace Controls
  taskScheduleView: TaskScheduleView = 'list';
  taskQuickFilter: TaskQuickFilter = 'all';
  taskStaffFilter = 'all';
  taskSearchQuery = '';
  selectedDayDate = this.formatDateIso(new Date());
  selectedWeekStart = this.getMondayIso(new Date());
  inlineProgressTaskId: string | null = null;
  updatingTaskId: string | null = null;
  deletingTaskId: string | null = null;

  // Notifications Inbox Filters
  activeTab: NotificationCategory | 'all' | 'unread' = 'all';
  selectedPriority: NotificationPriority | 'all' = 'all';
  searchQuery = '';

  // Modals
  showTaskFormModal = false;
  editingTaskId: string | null = null;
  taskFormError = '';
  staffPickerSearch = '';
  submittingTask = false;

  taskForm: {
    title: string;
    description: string;
    assignedUserIds: string[];
    startDate: string;
    endDate: string;
    status: TaskStatus;
    progressPercent: number;
    notes: string;
  } = this.createEmptyTaskForm();

  // Assign Staff Quick Modal (Hồ sơ học viên / chuyển giao nhanh)
  showAssignStaffModal = false;
  showDiffModal = false;
  selectedDiffLog: AdminActivityLogItem | null = null;
  selectedTargetForAssign: { type: 'student' | 'task'; id: string; name: string } | null = null;
  selectedStaffIdForAssign = '';
  submittingAssign = false;

  // Confirmation Dialog State
  showConfirmModal = false;
  confirmTitle = '';
  confirmMessage = '';
  confirmBtnText = 'Xác nhận xóa';
  confirmDanger = true;
  pendingConfirmAction: (() => Promise<void>) | null = null;

  private pollTimer?: number;

  ngOnInit(): void {
    void this.loadDashboard(true);
    this.startPolling();
  }

  ngOnDestroy(): void {
    if (this.pollTimer) {
      clearInterval(this.pollTimer);
    }
  }

  startPolling(): void {
    this.pollTimer = window.setInterval(async () => {
      try {
        const update = await this.opsService.checkUnread();
        const current = this.dashboard();
        if (current && update.unreadCount > current.unreadCount) {
          const diff = update.unreadCount - current.unreadCount;
          this.toast.show(
            `Hệ thống vừa ghi nhận ${diff} thông báo hoạt động mới.`,
            'info',
            'Hoạt động mới'
          );
          await this.loadDashboard(false);
        }
      } catch {
        // Bỏ qua lỗi polling ngầm
      }
    }, 25000);
  }

  // ---------------------------------------------------------------------------
  // RBAC PERMISSIONS
  // ---------------------------------------------------------------------------
  canViewTasks(): boolean {
    return (
      this.auth.hasPermission('tasks.view') ||
      this.auth.hasPermission('tasks.manage') ||
      this.auth.hasPermission('notifications.view')
    );
  }

  canCreateTask(): boolean {
    return this.auth.hasPermission('tasks.create') || this.auth.hasPermission('tasks.manage');
  }

  canManageTaskDetails(): boolean {
    return this.auth.hasPermission('tasks.manage');
  }

  canAssignTasks(): boolean {
    return this.auth.hasPermission('tasks.assign') || this.auth.hasPermission('tasks.manage');
  }

  canUpdateTaskProgress(task?: AdminTaskItem): boolean {
    const allowed =
      this.auth.hasPermission('tasks.update_progress') || this.auth.hasPermission('tasks.manage');
    if (!allowed) return false;
    if (!task) return true;
    return this.isTaskWithinScope(task);
  }

  canDeleteTask(task?: AdminTaskItem): boolean {
    const allowed = this.auth.hasPermission('tasks.delete') || this.auth.hasPermission('tasks.manage');
    if (!allowed) return false;
    if (!task) return true;
    return this.isTaskWithinScope(task);
  }

  canViewAuditLogs(): boolean {
    return this.auth.hasPermission('notifications.view_logs');
  }

  canMarkNotificationsRead(): boolean {
    return (
      this.auth.hasPermission('notifications.mark_read') ||
      this.auth.hasPermission('notifications.mark_all_read') ||
      this.auth.hasPermission('notifications.manage')
    );
  }

  canDeleteNotifications(): boolean {
    return (
      this.auth.hasPermission('notifications.delete') ||
      this.auth.hasPermission('notifications.manage')
    );
  }

  private isTaskWithinScope(task: AdminTaskItem): boolean {
    if (this.auth.isSuperAdminUser() || this.auth.getDataScope() === 'all') {
      return true;
    }
    if (this.auth.hasPermission('tasks.manage') && this.auth.getDataScope() === 'department') {
      return true;
    }
    const myId = this.auth.session()?.userId || '';
    const myUsername = this.auth.session()?.username || '';
    return (
      (myId !== '' && (task.assignedUserIds?.includes(myId) || task.assignedTo === myId || task.assignedById === myId)) ||
      (myUsername !== '' && task.assignees?.some((a) => a.username === myUsername))
    );
  }

  // ---------------------------------------------------------------------------
  // DATA LOADING & LIVE STAFF FETCH
  // ---------------------------------------------------------------------------
  async loadDashboard(showLoading = false): Promise<void> {
    if (showLoading) {
      this.loading.set(true);
    } else {
      this.refreshing.set(true);
    }

    try {
      const currentView = this.viewMode() === 'trash' ? 'trash' : 'inbox';
      const data = await this.opsService.getDashboardData(
        this.activeTab,
        this.selectedPriority,
        this.searchQuery.trim(),
        60,
        0,
        currentView
      );
      this.dashboard.set(data);
      if (Array.isArray(data.staff)) {
        this.staffList.set(data.staff);
        this.staffLoadError.set('');
      }
    } catch (err: any) {
      this.toast.show(
        err?.message || 'Không thể tải dữ liệu điều hành.',
        'danger',
        'Lỗi đồng bộ'
      );
    } finally {
      this.loading.set(false);
      this.refreshing.set(false);
    }
  }

  async refreshStaffFromServer(): Promise<void> {
    this.loadingStaff.set(true);
    this.staffLoadError.set('');
    try {
      const freshStaff = await this.opsService.getStaffList(false);
      this.staffList.set(freshStaff);
      const current = this.dashboard();
      if (current) {
        this.dashboard.set({ ...current, staff: freshStaff });
      }
    } catch (err: any) {
      this.staffLoadError.set(
        err?.message || 'Không thể tải danh sách nhân viên từ cơ sở dữ liệu.'
      );
    } finally {
      this.loadingStaff.set(false);
    }
  }

  // Nhân viên đang hoạt động dùng cho phân công mới
  get activeStaffOptions(): AdminStaffItem[] {
    return this.staffList().filter((s) => s.isActive);
  }

  // Nhân viên xuất hiện trong bộ lọc (bao gồm cả nhân viên cũ nếu có trong danh sách việc)
  get filterStaffOptions(): Array<{ id: string; name: string; role: string; isActive: boolean }> {
    const map = new Map<string, { id: string; name: string; role: string; isActive: boolean }>();
    for (const s of this.staffList()) {
      map.set(s.id, { id: s.id, name: s.name, role: s.role, isActive: s.isActive });
    }
    for (const t of this.allTasks) {
      for (const a of t.assignees || []) {
        if (!map.has(a.id)) {
          map.set(a.id, {
            id: a.id,
            name: a.name,
            role: a.role || 'Nhân viên cũ',
            isActive: false,
          });
        }
      }
    }
    return Array.from(map.values()).sort((a, b) => {
      if (a.isActive !== b.isActive) return a.isActive ? -1 : 1;
      return a.name.localeCompare(b.name, 'vi');
    });
  }

  // ---------------------------------------------------------------------------
  // TASK FILTERING, DAY & WEEK VIEWS
  // ---------------------------------------------------------------------------
  get allTasks(): AdminTaskItem[] {
    return this.dashboard()?.tasks || [];
  }

  get taskStatsSummary() {
    const tasks = this.allTasks;
    const today = this.formatDateIso(new Date());
    let notStarted = 0;
    let inProgress = 0;
    let completed = 0;
    let overdue = 0;
    let todayCount = 0;

    for (const t of tasks) {
      if (t.status === 'hoan_thanh') {
        completed++;
      } else {
        if (t.status === 'dang_thuc_hien') inProgress++;
        else notStarted++;
        if (this.isTaskOverdue(t)) overdue++;
      }
      if (this.taskCoversDate(t, today)) {
        todayCount++;
      }
    }

    return {
      total: tasks.length,
      today: todayCount,
      incomplete: notStarted + inProgress,
      notStarted,
      inProgress,
      completed,
      overdue,
    };
  }

  get filteredTasks(): AdminTaskItem[] {
    const today = this.formatDateIso(new Date());
    const weekStart = this.getMondayIso(new Date());
    const weekEnd = this.addDaysIso(weekStart, 6);
    const q = this.taskSearchQuery.trim().toLowerCase();
    const myId = this.auth.session()?.userId || '';
    const myUsername = this.auth.session()?.username || '';

    const filtered = this.allTasks.filter((t) => {
      // Quick filter
      if (this.taskQuickFilter === 'today' && !this.taskCoversDate(t, today)) {
        return false;
      }
      if (this.taskQuickFilter === 'this_week' && !this.taskOverlapsRange(t, weekStart, weekEnd)) {
        return false;
      }
      if (this.taskQuickFilter === 'incomplete' && t.status === 'hoan_thanh') {
        return false;
      }
      if (this.taskQuickFilter === 'hoan_thanh' && t.status !== 'hoan_thanh') {
        return false;
      }
      if (this.taskQuickFilter === 'overdue' && !this.isTaskOverdue(t)) {
        return false;
      }

      // Staff filter
      if (this.taskStaffFilter === 'me') {
        const matchesMe =
          (myId !== '' && (t.assignedUserIds?.includes(myId) || t.assignedTo === myId)) ||
          (myUsername !== '' && t.assignees?.some((a) => a.username === myUsername));
        if (!matchesMe) return false;
      } else if (this.taskStaffFilter !== 'all') {
        const matchesStaff =
          t.assignedUserIds?.includes(this.taskStaffFilter) ||
          t.assignedTo === this.taskStaffFilter ||
          t.assignees?.some((a) => a.id === this.taskStaffFilter);
        if (!matchesStaff) return false;
      }

      // Search text
      if (q) {
        const haystack = [
          t.title,
          t.description,
          t.assignedToName,
          t.notes || '',
          ...(t.assignees || []).map((a) => `${a.name} ${a.department || ''}`),
        ]
          .join(' ')
          .toLowerCase();
        if (!haystack.includes(q)) return false;
      }

      return true;
    });

    return this.sortTasksPriorityOrder(filtered);
  }

  get pagedTasks(): AdminTaskItem[] {
    const start = (this.tasksPage - 1) * this.pageSize;
    return this.filteredTasks.slice(start, start + this.pageSize);
  }

  get dayViewTasks(): AdminTaskItem[] {
    const dateStr = this.selectedDayDate || this.formatDateIso(new Date());
    const list = this.filteredTasks.filter((t) => this.taskCoversDate(t, dateStr));
    return this.sortTasksPriorityOrder(list);
  }

  get dayViewGroupedByStaff(): DayStaffGroup[] {
    const groups = new Map<string, DayStaffGroup>();
    for (const task of this.dayViewTasks) {
      const assignees = task.assignees?.length
        ? task.assignees
        : [{ id: task.assignedTo || 'unassigned', name: task.assignedToName || 'Chưa phân công', isActive: true }];

      for (const a of assignees) {
        if (this.taskStaffFilter !== 'all' && this.taskStaffFilter !== 'me' && a.id !== this.taskStaffFilter) {
          continue;
        }
        const existing = groups.get(a.id);
        if (existing) {
          existing.tasks.push(task);
        } else {
          groups.set(a.id, {
            staffId: a.id,
            staffName: a.name,
            isActive: a.isActive,
            tasks: [task],
          });
        }
      }
    }
    return Array.from(groups.values());
  }

  get weekViewColumns(): WeekDayColumn[] {
    const start = this.selectedWeekStart || this.getMondayIso(new Date());
    const today = this.formatDateIso(new Date());
    const dayNames = ['Thứ 2', 'Thứ 3', 'Thứ 4', 'Thứ 5', 'Thứ 6', 'Thứ 7', 'Chủ nhật'];
    const cols: WeekDayColumn[] = [];

    for (let i = 0; i < 7; i++) {
      const dateStr = this.addDaysIso(start, i);
      const dayTasks = this.sortTasksPriorityOrder(
        this.filteredTasks.filter((t) => this.taskCoversDate(t, dateStr))
      );
      cols.push({
        dateStr,
        dayName: dayNames[i],
        dateLabel: this.formatShortDate(dateStr),
        isToday: dateStr === today,
        tasks: dayTasks,
      });
    }

    return cols;
  }

  get weekRangeLabel(): string {
    const start = this.selectedWeekStart || this.getMondayIso(new Date());
    const end = this.addDaysIso(start, 6);
    return `${this.formatShortDate(start)} – ${this.formatFullDate(end)}`;
  }

  setTaskScheduleView(mode: TaskScheduleView): void {
    this.taskScheduleView = mode;
    this.tasksPage = 1;
  }

  setTaskQuickFilter(filter: TaskQuickFilter): void {
    this.taskQuickFilter = filter;
    this.tasksPage = 1;
  }

  onTaskFilterChange(): void {
    this.tasksPage = 1;
  }

  resetTaskFilters(): void {
    this.taskQuickFilter = 'all';
    this.taskStaffFilter = 'all';
    this.taskSearchQuery = '';
    this.tasksPage = 1;
  }

  shiftSelectedDay(deltaDays: number): void {
    this.selectedDayDate = this.addDaysIso(this.selectedDayDate || this.formatDateIso(new Date()), deltaDays);
  }

  goToTodayDay(): void {
    this.selectedDayDate = this.formatDateIso(new Date());
  }

  shiftSelectedWeek(deltaWeeks: number): void {
    this.selectedWeekStart = this.addDaysIso(
      this.selectedWeekStart || this.getMondayIso(new Date()),
      deltaWeeks * 7
    );
  }

  goToCurrentWeek(): void {
    this.selectedWeekStart = this.getMondayIso(new Date());
  }

  onTasksPageChange(page: number): void {
    this.tasksPage = page;
  }

  // ---------------------------------------------------------------------------
  // TASK CREATION, EDITING, PROGRESS & DELETION
  // ---------------------------------------------------------------------------
  private createEmptyTaskForm() {
    const today = this.formatDateIso(new Date());
    return {
      title: '',
      description: '',
      assignedUserIds: [] as string[],
      startDate: today,
      endDate: '',
      status: 'chua_thuc_hien' as TaskStatus,
      progressPercent: 0,
      notes: '',
    };
  }

  async openCreateTaskModal(presetDate?: string): Promise<void> {
    if (!this.canCreateTask()) {
      this.toast.show('Bạn không có quyền tạo công việc mới.', 'danger', 'Từ chối');
      return;
    }

    this.editingTaskId = null;
    this.taskFormError = '';
    this.staffPickerSearch = '';
    this.taskForm = this.createEmptyTaskForm();
    if (presetDate) {
      this.taskForm.startDate = presetDate;
    } else if (this.taskScheduleView === 'day' && this.selectedDayDate) {
      this.taskForm.startDate = this.selectedDayDate;
    }

    // Nếu không có quyền giao việc cho người khác -> tự chọn chính mình
    if (!this.canAssignTasks()) {
      const myId = this.auth.session()?.userId;
      if (myId) {
        this.taskForm.assignedUserIds = [myId];
      }
    }

    this.showTaskFormModal = true;
    await this.refreshStaffFromServer();
  }

  async openEditTaskModal(task: AdminTaskItem, event?: Event): Promise<void> {
    if (event) event.stopPropagation();
    if (!this.canManageTaskDetails() && !this.canAssignTasks()) {
      this.toast.show('Bạn chỉ có quyền cập nhật tiến độ cho công việc này.', 'warning');
      return;
    }

    this.editingTaskId = task.id;
    this.taskFormError = '';
    this.staffPickerSearch = '';
    const assignedIds = task.assignedUserIds?.length
      ? [...task.assignedUserIds]
      : task.assignedTo
      ? [task.assignedTo]
      : [];

    this.taskForm = {
      title: task.title || '',
      description: task.description || '',
      assignedUserIds: assignedIds,
      startDate: task.startDate || this.formatDateIso(new Date()),
      endDate: task.endDate || '',
      status: task.status,
      progressPercent: typeof task.progressPercent === 'number' ? task.progressPercent : 0,
      notes: task.notes || '',
    };

    this.showTaskFormModal = true;
    await this.refreshStaffFromServer();
  }

  closeTaskFormModal(): void {
    this.showTaskFormModal = false;
    this.editingTaskId = null;
    this.taskFormError = '';
  }

  // Nhân viên khả dụng hiển thị trong trình chọn nhân viên của Modal
  get modalStaffPickerList(): Array<{
    id: string;
    name: string;
    role: string;
    department: string;
    isActive: boolean;
    isSelected: boolean;
  }> {
    const q = this.staffPickerSearch.trim().toLowerCase();
    const selectedSet = new Set(this.taskForm.assignedUserIds);
    const seen = new Set<string>();
    const items: Array<{
      id: string;
      name: string;
      role: string;
      department: string;
      isActive: boolean;
      isSelected: boolean;
    }> = [];

    for (const s of this.staffList()) {
      seen.add(s.id);
      const isSelected = selectedSet.has(s.id);
      // Hiện nhân viên đang active; nếu bị khóa thì chỉ hiện khi đã được chọn ở công việc cũ
      if (!s.isActive && !isSelected) continue;
      items.push({
        id: s.id,
        name: s.name,
        role: s.role,
        department: s.department || '',
        isActive: s.isActive,
        isSelected,
      });
    }

    // Bảo toàn nhân viên đã xóa khỏi CSDL nếu đang nằm trong công việc đang sửa
    if (this.editingTaskId) {
      const existingTask = this.allTasks.find((t) => t.id === this.editingTaskId);
      for (const oldA of existingTask?.assignees || []) {
        if (!seen.has(oldA.id) && selectedSet.has(oldA.id)) {
          items.push({
            id: oldA.id,
            name: oldA.name,
            role: oldA.role || 'Đã ngừng hoạt động',
            department: oldA.department || '',
            isActive: false,
            isSelected: true,
          });
        }
      }
    }

    return items.filter((item) => {
      if (!q) return true;
      return `${item.name} ${item.role} ${item.department}`.toLowerCase().includes(q);
    });
  }

  isStaffCheckedInForm(staffId: string): boolean {
    return this.taskForm.assignedUserIds.includes(staffId);
  }

  toggleStaffInForm(staffId: string): void {
    if (!this.canAssignTasks()) return;
    const idx = this.taskForm.assignedUserIds.indexOf(staffId);
    if (idx >= 0) {
      this.taskForm.assignedUserIds = this.taskForm.assignedUserIds.filter((id) => id !== staffId);
    } else {
      this.taskForm.assignedUserIds = [...this.taskForm.assignedUserIds, staffId];
    }
    this.taskFormError = '';
  }

  applyQuickDateRange(preset: 'today' | 'tomorrow' | 'this_week' | 'next_week'): void {
    const today = new Date();
    if (preset === 'today') {
      this.taskForm.startDate = this.formatDateIso(today);
      this.taskForm.endDate = '';
    } else if (preset === 'tomorrow') {
      const tm = new Date(today.getTime() + 86400000);
      this.taskForm.startDate = this.formatDateIso(tm);
      this.taskForm.endDate = '';
    } else if (preset === 'this_week') {
      const mon = this.getMondayIso(today);
      this.taskForm.startDate = mon;
      this.taskForm.endDate = this.addDaysIso(mon, 6);
    } else if (preset === 'next_week') {
      const nextMon = this.addDaysIso(this.getMondayIso(today), 7);
      this.taskForm.startDate = nextMon;
      this.taskForm.endDate = this.addDaysIso(nextMon, 6);
    }
    this.taskFormError = '';
  }

  onTaskFormStatusChange(status: TaskStatus): void {
    this.taskForm.status = status;
    if (status === 'hoan_thanh') {
      this.taskForm.progressPercent = 100;
    } else if (status === 'chua_thuc_hien') {
      this.taskForm.progressPercent = 0;
    } else if (this.taskForm.progressPercent <= 0 || this.taskForm.progressPercent >= 100) {
      this.taskForm.progressPercent = 50;
    }
  }

  onTaskFormProgressChange(val: number): void {
    const pct = Math.max(0, Math.min(100, Number(val) || 0));
    this.taskForm.progressPercent = pct;
    if (pct >= 100) {
      this.taskForm.status = 'hoan_thanh';
    } else if (pct > 0) {
      this.taskForm.status = 'dang_thuc_hien';
    } else {
      this.taskForm.status = 'chua_thuc_hien';
    }
  }

  async submitTaskForm(): Promise<void> {
    this.taskFormError = '';
    const title = this.taskForm.title.trim();
    if (!title) {
      this.taskFormError = 'Vui lòng nhập nội dung công việc.';
      return;
    }
    if (!this.taskForm.assignedUserIds.length) {
      this.taskFormError = 'Vui lòng chọn ít nhất 1 nhân viên thực hiện.';
      return;
    }
    if (!this.taskForm.startDate) {
      this.taskFormError = 'Vui lòng chọn ngày bắt đầu.';
      return;
    }
    if (this.taskForm.endDate && this.taskForm.endDate < this.taskForm.startDate) {
      this.taskFormError = 'Ngày kết thúc không được nhỏ hơn ngày bắt đầu.';
      return;
    }

    this.submittingTask = true;
    try {
      const payload = {
        title,
        description: this.taskForm.description.trim(),
        assignedUserIds: this.taskForm.assignedUserIds,
        startDate: this.taskForm.startDate,
        endDate: this.taskForm.endDate ? this.taskForm.endDate : null,
        status: this.taskForm.status,
        progressPercent: this.taskForm.progressPercent,
        notes: this.taskForm.notes.trim(),
      };

      if (this.editingTaskId) {
        await this.opsService.updateTask(this.editingTaskId, payload);
        this.toast.show('Đã cập nhật thông tin công việc thành công.', 'success');
      } else {
        await this.opsService.createTask(payload);
        this.toast.show('Đã tạo và phân công công việc mới thành công.', 'success');
      }

      this.closeTaskFormModal();
      await this.loadDashboard(false);
    } catch (err: any) {
      this.taskFormError = err?.error?.message || err?.message || 'Không thể lưu công việc.';
    } finally {
      this.submittingTask = false;
    }
  }

  toggleInlineProgressEditor(taskId: string, event: Event): void {
    event.stopPropagation();
    this.inlineProgressTaskId = this.inlineProgressTaskId === taskId ? null : taskId;
  }

  async quickSetTaskProgress(
    task: AdminTaskItem,
    progressPercent: number,
    event?: Event
  ): Promise<void> {
    if (event) event.stopPropagation();
    if (!this.canUpdateTaskProgress(task)) {
      this.toast.show('Bạn không có quyền cập nhật tiến độ công việc này.', 'warning');
      return;
    }

    const prevStatus = task.status;
    const prevProgress = task.progressPercent;
    const pct = Math.max(0, Math.min(100, progressPercent));

    task.progressPercent = pct;
    task.status = pct >= 100 ? 'hoan_thanh' : pct > 0 ? 'dang_thuc_hien' : 'chua_thuc_hien';
    this.updatingTaskId = task.id;
    this.inlineProgressTaskId = null;

    try {
      const res = await this.opsService.updateTaskProgress(task.id, {
        progressPercent: pct,
        status: task.status,
      });
      this.applyUpdatedTaskLocal(res.task, res.stats);
      this.toast.show(
        pct >= 100
          ? `Đã đánh dấu hoàn thành: "${task.title}"`
          : `Đã cập nhật tiến độ (${pct}%): "${task.title}"`,
        'success'
      );
    } catch (err: any) {
      task.status = prevStatus;
      task.progressPercent = prevProgress;
      this.toast.show(
        err?.error?.message || err?.message || 'Không thể cập nhật tiến độ công việc.',
        'danger'
      );
    } finally {
      this.updatingTaskId = null;
    }
  }

  async quickChangeTaskStatus(
    task: AdminTaskItem,
    newStatus: TaskStatus,
    event?: Event
  ): Promise<void> {
    if (event) event.stopPropagation();
    if (!this.canUpdateTaskProgress(task)) {
      this.toast.show('Bạn không có quyền thay đổi trạng thái công việc này.', 'warning');
      return;
    }

    const targetPct =
      newStatus === 'hoan_thanh'
        ? 100
        : newStatus === 'chua_thuc_hien'
        ? 0
        : task.progressPercent > 0 && task.progressPercent < 100
        ? task.progressPercent
        : 50;

    const prevStatus = task.status;
    const prevProgress = task.progressPercent;
    task.status = newStatus;
    task.progressPercent = targetPct;
    this.updatingTaskId = task.id;

    try {
      const res = await this.opsService.updateTaskProgress(task.id, {
        status: newStatus,
        progressPercent: targetPct,
      });
      this.applyUpdatedTaskLocal(res.task, res.stats);
      this.toast.show(
        newStatus === 'hoan_thanh'
          ? `Đã hoàn thành công việc "${task.title}".`
          : `Đã cập nhật trạng thái: ${this.getTaskStatusMeta(newStatus).label}`,
        'success'
      );
    } catch (err: any) {
      task.status = prevStatus;
      task.progressPercent = prevProgress;
      this.toast.show(
        err?.error?.message || err?.message || 'Không thể cập nhật trạng thái.',
        'danger'
      );
    } finally {
      this.updatingTaskId = null;
    }
  }

  async toggleTaskCompletion(task: AdminTaskItem, event?: Event): Promise<void> {
    if (event) event.stopPropagation();
    const nextPct = task.status === 'hoan_thanh' ? 50 : 100;
    await this.quickSetTaskProgress(task, nextPct);
  }

  confirmDeleteTask(task: AdminTaskItem, event?: Event): void {
    if (event) event.stopPropagation();
    if (!this.canDeleteTask(task)) {
      this.toast.show('Bạn không có quyền xóa công việc này.', 'danger');
      return;
    }

    this.openConfirmModal(
      'Xóa công việc',
      `Bạn có chắc chắn muốn xóa công việc "${task.title}" (Giao cho: ${task.assignedToName})?`,
      'Xác nhận xóa',
      async () => {
        this.deletingTaskId = task.id;
        try {
          const res = await this.opsService.deleteTask(task.id);
          const current = this.dashboard();
          if (current) {
            current.tasks = current.tasks.filter((t) => t.id !== task.id);
            if (res.stats) {
              current.stats = res.stats;
            }
            this.dashboard.set({ ...current });
          }
          this.toast.show('Đã xóa công việc thành công.', 'success');
        } catch (err: any) {
          this.toast.show(
            err?.error?.message || err?.message || 'Không thể xóa công việc.',
            'danger'
          );
        } finally {
          this.deletingTaskId = null;
        }
      }
    );
  }

  private applyUpdatedTaskLocal(updated: AdminTaskItem, stats?: any): void {
    const current = this.dashboard();
    if (!current) return;
    current.tasks = current.tasks.map((t) => (t.id === updated.id ? updated : t));
    if (stats) {
      current.stats = stats;
    }
    this.dashboard.set({ ...current });
  }

  // ---------------------------------------------------------------------------
  // NOTIFICATIONS: COMPACT PANEL + FULL INBOX & TRASH
  // ---------------------------------------------------------------------------
  get compactNotifications(): AdminNotificationItem[] {
    const list = this.dashboard()?.notifications || [];
    const filtered = list.filter((item) => {
      if (this.compactNotifCategory === 'all') return true;
      if (this.compactNotifCategory === 'unread') return !item.isRead;
      return item.category === this.compactNotifCategory;
    });
    return filtered.slice(0, 6);
  }

  get pagedNotifications(): AdminNotificationItem[] {
    const list = this.dashboard()?.notifications || [];
    const start = (this.feedPage - 1) * this.pageSize;
    return list.slice(start, start + this.pageSize);
  }

  get pagedTrashNotifications(): AdminNotificationItem[] {
    const list = this.dashboard()?.notifications || [];
    const start = (this.trashPage - 1) * this.pageSize;
    return list.slice(start, start + this.pageSize);
  }

  get pagedPendingProfiles(): any[] {
    const list = this.dashboard()?.pendingProfiles || [];
    const start = (this.profilesPage - 1) * this.pageSize;
    return list.slice(start, start + this.pageSize);
  }

  get pagedActivities(): AdminActivityLogItem[] {
    const list = this.dashboard()?.activities || [];
    const start = (this.activitiesPage - 1) * this.pageSize;
    return list.slice(start, start + this.pageSize);
  }

  onFeedPageChange(page: number): void {
    this.feedPage = page;
  }

  onTrashPageChange(page: number): void {
    this.trashPage = page;
  }

  onProfilesPageChange(page: number): void {
    this.profilesPage = page;
  }

  onActivitiesPageChange(page: number): void {
    this.activitiesPage = page;
  }

  toggleCompactNotifications(): void {
    this.notificationsCollapsed.set(!this.notificationsCollapsed());
  }

  async selectTab(tab: NotificationCategory | 'all' | 'unread'): Promise<void> {
    this.activeTab = tab;
    this.feedPage = 1;
    this.trashPage = 1;
    this.clearSelection();
    await this.loadDashboard(false);
  }

  async selectPriority(p: NotificationPriority | 'all'): Promise<void> {
    this.selectedPriority = p;
    this.feedPage = 1;
    this.trashPage = 1;
    this.clearSelection();
    await this.loadDashboard(false);
  }

  async onSearchSubmit(): Promise<void> {
    this.feedPage = 1;
    this.trashPage = 1;
    this.clearSelection();
    await this.loadDashboard(false);
  }

  async clearSearch(): Promise<void> {
    this.searchQuery = '';
    this.feedPage = 1;
    this.trashPage = 1;
    this.clearSelection();
    await this.loadDashboard(false);
  }

  // Batch Selection
  isSelected(id: string): boolean {
    return this.selectedNotificationIds().has(id);
  }

  toggleSelect(id: string, event?: Event): void {
    if (event) event.stopPropagation();
    const current = new Set(this.selectedNotificationIds());
    if (current.has(id)) current.delete(id);
    else current.add(id);
    this.selectedNotificationIds.set(current);
  }

  isAllSelectedOnPage(): boolean {
    const list =
      this.viewMode() === 'trash' ? this.pagedTrashNotifications : this.pagedNotifications;
    if (list.length === 0) return false;
    const current = this.selectedNotificationIds();
    return list.every((item) => current.has(item.id));
  }

  toggleSelectAllOnPage(): void {
    const list =
      this.viewMode() === 'trash' ? this.pagedTrashNotifications : this.pagedNotifications;
    if (list.length === 0) return;

    const current = new Set(this.selectedNotificationIds());
    if (this.isAllSelectedOnPage()) {
      list.forEach((item) => current.delete(item.id));
    } else {
      list.forEach((item) => current.add(item.id));
    }
    this.selectedNotificationIds.set(current);
  }

  clearSelection(): void {
    this.selectedNotificationIds.set(new Set<string>());
  }

  openNotificationDetail(item: AdminNotificationItem): void {
    if (!item.isRead) {
      void this.markAsRead(item);
    }
    this.selectedNotification.set(item);
    this.viewMode.set('detail');
  }

  backToWorkspace(): void {
    this.viewMode.set('workspace');
    this.selectedNotification.set(null);
  }

  backToFeed(): void {
    this.viewMode.set('feed');
    this.selectedNotification.set(null);
  }

  switchViewMode(
    mode: 'workspace' | 'feed' | 'trash' | 'pending_profiles' | 'audit_logs'
  ): void {
    this.viewMode.set(mode);
    this.clearSelection();
    if (mode === 'workspace') {
      this.selectedNotification.set(null);
      void this.loadDashboard(false);
    } else if (mode === 'feed') {
      this.feedPage = 1;
      this.selectedNotification.set(null);
      void this.loadDashboard(false);
    } else if (mode === 'trash') {
      this.trashPage = 1;
      this.selectedNotification.set(null);
      void this.loadDashboard(false);
    } else if (mode === 'pending_profiles') {
      this.profilesPage = 1;
    } else if (mode === 'audit_logs') {
      this.activitiesPage = 1;
    }
  }

  // Notification Actions
  async markAsRead(item: AdminNotificationItem, event?: Event): Promise<void> {
    if (event) event.stopPropagation();
    if (item.isRead) return;

    item.isRead = true;
    try {
      const res = await this.opsService.markAsRead(item.id);
      const current = this.dashboard();
      if (current) {
        current.unreadCount = res.unreadCount;
        current.stats.unreadNotifications = res.unreadCount;
        this.dashboard.set({ ...current });
      }
    } catch {
      item.isRead = false;
    }
  }

  async toggleMarkRead(item: AdminNotificationItem, event?: Event): Promise<void> {
    if (event) event.stopPropagation();
    if (item.isRead) {
      try {
        const res = await this.opsService.markAsUnread(item.id);
        item.isRead = false;
        const current = this.dashboard();
        if (current) {
          current.unreadCount = res.unreadCount;
          current.stats.unreadNotifications = res.unreadCount;
          this.dashboard.set({ ...current });
        }
        this.toast.show('Đã chuyển thành chưa đọc.', 'info');
      } catch {
        this.toast.show('Không thể cập nhật trạng thái.', 'danger');
      }
    } else {
      await this.markAsRead(item, event);
      this.toast.show('Đã đánh dấu là đã đọc.', 'success');
    }
  }

  async markAllAsRead(): Promise<void> {
    try {
      await this.opsService.markAllAsRead();
      const current = this.dashboard();
      if (current) {
        current.notifications.forEach((n) => (n.isRead = true));
        current.unreadCount = 0;
        current.stats.unreadNotifications = 0;
        this.dashboard.set({ ...current });
      }
      this.toast.show('Đã đánh dấu tất cả thông báo là đã đọc.', 'success');
    } catch {
      this.toast.show('Không thể đánh dấu đã đọc.', 'danger');
    }
  }

  async bulkMarkAsRead(): Promise<void> {
    const ids = Array.from(this.selectedNotificationIds());
    if (ids.length === 0) return;

    try {
      const res = await this.opsService.markMultipleAsRead(ids);
      const current = this.dashboard();
      if (current) {
        current.notifications.forEach((n) => {
          if (ids.includes(n.id)) n.isRead = true;
        });
        current.unreadCount = res.unreadCount;
        current.stats.unreadNotifications = res.unreadCount;
        this.dashboard.set({ ...current });
      }
      this.clearSelection();
      this.toast.show(`Đã đánh dấu ${ids.length} thông báo là đã đọc.`, 'success');
    } catch {
      this.toast.show('Không thể đánh dấu đã đọc hàng loạt.', 'danger');
    }
  }

  async moveToTrash(item: AdminNotificationItem, event?: Event): Promise<void> {
    if (event) event.stopPropagation();
    try {
      const res = await this.opsService.moveToTrash(item.id);
      const current = this.dashboard();
      if (current) {
        current.notifications = current.notifications.filter((n) => n.id !== item.id);
        current.total = Math.max(0, current.total - 1);
        current.unreadCount = res.unreadCount;
        current.trashCount = res.trashCount;
        current.stats.unreadNotifications = res.unreadCount;
        if (current.stats.trashNotifications !== undefined) {
          current.stats.trashNotifications = res.trashCount;
        }
        this.dashboard.set({ ...current });
      }
      if (this.selectedNotification()?.id === item.id) {
        this.backToFeed();
      }
      this.toast.show('Đã chuyển thông báo vào thùng rác (lưu trữ 30 ngày).', 'info');
    } catch {
      this.toast.show('Không thể chuyển vào thùng rác.', 'danger');
    }
  }

  async bulkMoveToTrash(): Promise<void> {
    const ids = Array.from(this.selectedNotificationIds());
    if (ids.length === 0) return;

    try {
      const res = await this.opsService.bulkTrash(ids);
      const current = this.dashboard();
      if (current) {
        current.notifications = current.notifications.filter((n) => !ids.includes(n.id));
        current.total = Math.max(0, current.total - ids.length);
        current.unreadCount = res.unreadCount;
        current.trashCount = res.trashCount;
        current.stats.unreadNotifications = res.unreadCount;
        if (current.stats.trashNotifications !== undefined) {
          current.stats.trashNotifications = res.trashCount;
        }
        this.dashboard.set({ ...current });
      }
      this.clearSelection();
      this.toast.show(`Đã chuyển ${ids.length} thông báo vào thùng rác.`, 'info');
    } catch {
      this.toast.show('Không thể chuyển vào thùng rác.', 'danger');
    }
  }

  async restoreFromTrash(item: AdminNotificationItem, event?: Event): Promise<void> {
    if (event) event.stopPropagation();
    try {
      const res = await this.opsService.restoreFromTrash(item.id);
      const current = this.dashboard();
      if (current) {
        current.notifications = current.notifications.filter((n) => n.id !== item.id);
        current.total = Math.max(0, current.total - 1);
        current.unreadCount = res.unreadCount;
        current.trashCount = res.trashCount;
        current.stats.unreadNotifications = res.unreadCount;
        this.dashboard.set({ ...current });
      }
      this.toast.show('Đã khôi phục thông báo về hộp thư đến.', 'success');
    } catch {
      this.toast.show('Không thể khôi phục thông báo.', 'danger');
    }
  }

  async bulkRestoreFromTrash(): Promise<void> {
    const ids = Array.from(this.selectedNotificationIds());
    if (ids.length === 0) return;

    try {
      const res = await this.opsService.bulkRestore(ids);
      const current = this.dashboard();
      if (current) {
        current.notifications = current.notifications.filter((n) => !ids.includes(n.id));
        current.total = Math.max(0, current.total - ids.length);
        current.unreadCount = res.unreadCount;
        current.trashCount = res.trashCount;
        current.stats.unreadNotifications = res.unreadCount;
        this.dashboard.set({ ...current });
      }
      this.clearSelection();
      this.toast.show(`Đã khôi phục ${ids.length} thông báo về hộp thư đến.`, 'success');
    } catch {
      this.toast.show('Không thể khôi phục thông báo.', 'danger');
    }
  }

  // Confirm Dialog
  openConfirmModal(
    title: string,
    message: string,
    btnText: string,
    action: () => Promise<void>
  ): void {
    this.confirmTitle = title;
    this.confirmMessage = message;
    this.confirmBtnText = btnText;
    this.confirmDanger = true;
    this.pendingConfirmAction = action;
    this.showConfirmModal = true;
  }

  closeConfirmModal(): void {
    this.showConfirmModal = false;
    this.pendingConfirmAction = null;
  }

  async executeConfirmAction(): Promise<void> {
    if (this.pendingConfirmAction) {
      const action = this.pendingConfirmAction;
      this.closeConfirmModal();
      await action();
    }
  }

  permanentDelete(item: AdminNotificationItem, event?: Event): void {
    if (event) event.stopPropagation();
    this.openConfirmModal(
      'Xác nhận xóa vĩnh viễn',
      `Bạn có chắc chắn muốn xóa vĩnh viễn thông báo "${item.title}"? Hành động này không thể hoàn tác.`,
      'Xóa vĩnh viễn',
      async () => {
        try {
          const res = await this.opsService.permanentDelete(item.id);
          const current = this.dashboard();
          if (current) {
            current.notifications = current.notifications.filter((n) => n.id !== item.id);
            current.total = Math.max(0, current.total - 1);
            current.unreadCount = res.unreadCount;
            current.trashCount = res.trashCount;
            current.stats.unreadNotifications = res.unreadCount;
            this.dashboard.set({ ...current });
          }
          this.toast.show('Đã xóa vĩnh viễn thông báo.', 'success');
        } catch {
          this.toast.show('Không thể xóa vĩnh viễn thông báo.', 'danger');
        }
      }
    );
  }

  bulkPermanentDelete(): void {
    const ids = Array.from(this.selectedNotificationIds());
    if (ids.length === 0) return;

    this.openConfirmModal(
      'Xác nhận xóa vĩnh viễn',
      `Bạn có chắc chắn muốn xóa vĩnh viễn ${ids.length} thông báo đã chọn? Hành động này sẽ xóa hoàn toàn và không thể hoàn tác.`,
      `Xóa vĩnh viễn ${ids.length} thông báo`,
      async () => {
        try {
          const res = await this.opsService.bulkPermanentDelete(ids);
          const current = this.dashboard();
          if (current) {
            current.notifications = current.notifications.filter((n) => !ids.includes(n.id));
            current.total = Math.max(0, current.total - ids.length);
            current.unreadCount = res.unreadCount;
            current.trashCount = res.trashCount;
            current.stats.unreadNotifications = res.unreadCount;
            this.dashboard.set({ ...current });
          }
          this.clearSelection();
          this.toast.show(`Đã xóa vĩnh viễn ${ids.length} thông báo khỏi hệ thống.`, 'success');
        } catch {
          this.toast.show('Không thể xóa vĩnh viễn thông báo.', 'danger');
        }
      }
    );
  }

  emptyAllTrash(): void {
    this.openConfirmModal(
      'Dọn sạch thùng rác',
      'Bạn có chắc chắn muốn xóa toàn bộ thông báo trong thùng rác không? Tất cả thông báo này sẽ bị xóa vĩnh viễn và không thể khôi phục.',
      'Dọn sạch tất cả',
      async () => {
        try {
          await this.opsService.emptyTrash();
          const current = this.dashboard();
          if (current) {
            current.notifications = [];
            current.total = 0;
            current.trashCount = 0;
            if (current.stats.trashNotifications !== undefined) {
              current.stats.trashNotifications = 0;
            }
            this.dashboard.set({ ...current });
          }
          this.clearSelection();
          this.toast.show('Đã dọn sạch thùng rác thành công.', 'success');
        } catch {
          this.toast.show('Không thể dọn sạch thùng rác.', 'danger');
        }
      }
    );
  }

  async purgeExpiredTrash(): Promise<void> {
    try {
      const res = await this.opsService.purgeExpiredTrash();
      await this.loadDashboard(false);
      this.toast.show(res.message || 'Đã dọn dẹp các thông báo hết hạn 30 ngày.', 'info');
    } catch {
      this.toast.show('Không thể dọn dẹp thùng rác. Vui lòng thử lại.', 'danger');
    }
  }

  navigateToTarget(item: AdminNotificationItem, event?: Event): void {
    if (event) event.stopPropagation();
    if (!item.isRead) {
      void this.markAsRead(item);
    }

    const target = item.target;
    if (target.type === 'student') {
      this.navigateSection.emit({ section: 'students', id: target.id });
    } else if (target.type === 'order') {
      this.navigateSection.emit({ section: 'orders', id: target.id });
    } else if (target.type === 'user') {
      this.navigateSection.emit({ section: 'users', id: target.id });
    } else if (target.type === 'task') {
      this.viewMode.set('workspace');
    } else if (target.type === 'system' || target.type === 'security') {
      this.navigateSection.emit({ section: 'security' });
    }
  }

  // Assign Staff Quick Modal (Hồ sơ học viên / chuyển giao nhanh)
  async openAssignModal(
    type: 'student' | 'task',
    id: string,
    name: string,
    event?: Event
  ): Promise<void> {
    if (event) event.stopPropagation();
    this.selectedTargetForAssign = { type, id, name };
    this.showAssignStaffModal = true;
    await this.refreshStaffFromServer();
    this.selectedStaffIdForAssign = this.activeStaffOptions[0]?.id || '';
  }

  closeAssignModal(): void {
    this.showAssignStaffModal = false;
    this.selectedTargetForAssign = null;
  }

  async submitAssignStaff(): Promise<void> {
    if (!this.selectedTargetForAssign || !this.selectedStaffIdForAssign) return;

    this.submittingAssign = true;
    try {
      const res = await this.opsService.assignStaff(
        this.selectedTargetForAssign.type,
        this.selectedTargetForAssign.id,
        this.selectedStaffIdForAssign
      );
      this.toast.show(res.message || 'Đã phân công thành công!', 'success');
      this.closeAssignModal();
      await this.loadDashboard(false);
    } catch (err: any) {
      this.toast.show(err?.error?.message || err?.message || 'Lỗi khi phân công nhân sự.', 'danger');
    } finally {
      this.submittingAssign = false;
    }
  }

  // Diff Modal
  openDiffModal(log: AdminActivityLogItem, event?: Event): void {
    if (event) event.stopPropagation();
    this.selectedDiffLog = log;
    this.showDiffModal = true;
  }

  closeDiffModal(): void {
    this.showDiffModal = false;
    this.selectedDiffLog = null;
  }

  // ---------------------------------------------------------------------------
  // DATE & PRESENTATION HELPERS
  // ---------------------------------------------------------------------------
  private formatDateIso(d: Date): string {
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
  }

  private getMondayIso(d: Date): string {
    const copy = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    const day = copy.getDay(); // 0 = CN, 1 = T2 ... 6 = T7
    const diffToMon = day === 0 ? -6 : 1 - day;
    copy.setDate(copy.getDate() + diffToMon);
    return this.formatDateIso(copy);
  }

  private addDaysIso(dateStr: string, delta: number): string {
    const [y, m, d] = dateStr.split('-').map(Number);
    const dt = new Date(y, (m || 1) - 1, d || 1);
    dt.setDate(dt.getDate() + delta);
    return this.formatDateIso(dt);
  }

  formatShortDate(dateStr?: string | null): string {
    if (!dateStr) return '';
    const parts = dateStr.slice(0, 10).split('-');
    if (parts.length !== 3) return dateStr;
    return `${parts[2]}/${parts[1]}`;
  }

  formatFullDate(dateStr?: string | null): string {
    if (!dateStr) return '';
    const parts = dateStr.slice(0, 10).split('-');
    if (parts.length !== 3) return dateStr;
    return `${parts[2]}/${parts[1]}/${parts[0]}`;
  }

  formatTaskDateRange(task: AdminTaskItem): string {
    const start = this.formatFullDate(task.startDate);
    if (!task.endDate || task.endDate === task.startDate) {
      return `${start}`;
    }
    return `${this.formatShortDate(task.startDate)} – ${this.formatFullDate(task.endDate)}`;
  }

  taskCoversDate(task: AdminTaskItem, dateStr: string): boolean {
    const start = task.startDate || this.formatDateIso(new Date());
    const end = task.endDate || start;
    return start <= dateStr && end >= dateStr;
  }

  taskOverlapsRange(task: AdminTaskItem, rangeStart: string, rangeEnd: string): boolean {
    const start = task.startDate || this.formatDateIso(new Date());
    const end = task.endDate || start;
    return start <= rangeEnd && end >= rangeStart;
  }

  isTaskOverdue(task: AdminTaskItem): boolean {
    if (task.status === 'hoan_thanh') return false;
    if (task.isOverdue) return true;
    const deadline = task.endDate || task.startDate;
    if (!deadline) return false;
    return deadline < this.formatDateIso(new Date());
  }

  getTaskOverdueDays(task: AdminTaskItem): number {
    if (!this.isTaskOverdue(task)) return 0;
    const deadline = task.endDate || task.startDate;
    const [y, m, d] = deadline.split('-').map(Number);
    const dueMs = new Date(y, (m || 1) - 1, d || 1).getTime();
    const todayStr = this.formatDateIso(new Date());
    const [ty, tm, td] = todayStr.split('-').map(Number);
    const todayMs = new Date(ty, (tm || 1) - 1, td || 1).getTime();
    return Math.max(1, Math.round((todayMs - dueMs) / 86400000));
  }

  private getTaskDistanceAndAnchor(
    task: AdminTaskItem,
    todayIso: string,
  ): { distanceDays: number; anchorDate: string } {
    const normalizeIso = (val?: string | null): string => {
      const m = (val || '').trim().match(/^(\d{4}-\d{2}-\d{2})/);
      return m ? m[1] : '';
    };

    let startStr = normalizeIso(task.startDate);
    let endStr = normalizeIso(task.endDate || task.dueAt || startStr);
    if (!startStr && !endStr) {
      return { distanceDays: Number.MAX_SAFE_INTEGER, anchorDate: '' };
    }
    if (!startStr) startStr = endStr;
    if (!endStr || endStr < startStr) endStr = startStr;

    const toUtcDayNumber = (iso: string): number => {
      const [y, m, d] = iso.split('-').map(Number);
      return Math.floor(Date.UTC(y, m - 1, d) / 86400000);
    };

    const todayDay = toUtcDayNumber(todayIso);
    const startDay = toUtcDayNumber(startStr);
    const endDay = toUtcDayNumber(endStr);

    if (startDay <= todayDay && todayDay <= endDay) {
      return { distanceDays: 0, anchorDate: todayIso };
    }
    if (endDay < todayDay) {
      return { distanceDays: todayDay - endDay, anchorDate: endStr };
    }
    return { distanceDays: startDay - todayDay, anchorDate: startStr };
  }

  private sortTasksPriorityOrder(tasks: AdminTaskItem[]): AdminTaskItem[] {
    const todayIso = this.formatDateIso(new Date());
    const statusWeight: Record<string, number> = {
      dang_thuc_hien: 1,
      chua_thuc_hien: 2,
      hoan_thanh: 3,
    };

    return tasks.slice().sort((a, b) => {
      const aMeta = this.getTaskDistanceAndAnchor(a, todayIso);
      const bMeta = this.getTaskDistanceAndAnchor(b, todayIso);

      if (aMeta.distanceDays !== bMeta.distanceDays) {
        return aMeta.distanceDays - bMeta.distanceDays;
      }

      if (aMeta.anchorDate !== bMeta.anchorDate) {
        return bMeta.anchorDate.localeCompare(aMeta.anchorDate);
      }

      const wa = statusWeight[a.status || 'chua_thuc_hien'] ?? 2;
      const wb = statusWeight[b.status || 'chua_thuc_hien'] ?? 2;
      if (wa !== wb) {
        return wa - wb;
      }

      const bUpdated = b.updatedAt || b.createdAt || '';
      const aUpdated = a.updatedAt || a.createdAt || '';
      return bUpdated.localeCompare(aUpdated);
    });
  }

  getStaffInitials(name: string): string {
    const parts = (name || '').trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return '?';
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return `${parts[0][0]}${parts[parts.length - 1][0]}`.toUpperCase();
  }

  getAssigneesTooltip(assignees: TaskAssignee[]): string {
    if (!assignees?.length) return 'Chưa phân công';
    return assignees
      .map((a) => {
        const suffix = a.isMissing ? ' (Ngừng hoạt động)' : !a.isActive ? ' (Đã khóa)' : '';
        return `${a.name}${a.role ? ' - ' + a.role : ''}${suffix}`;
      })
      .join('\n');
  }

  parseVietnamTimestamp(dateStr: string): number {
    if (!dateStr) return NaN;
    const trimmed = String(dateStr).trim();
    if (/[Z+-]\d\d:?\d\d?$/.test(trimmed) || trimmed.endsWith('Z')) {
      return new Date(trimmed).getTime();
    }
    const isoFormat = trimmed.replace(' ', 'T') + '+07:00';
    const parsed = new Date(isoFormat).getTime();
    return isNaN(parsed) ? new Date(trimmed).getTime() : parsed;
  }

  timeAgo(dateStr: string): string {
    if (!dateStr) return '';
    const time = this.parseVietnamTimestamp(dateStr);
    if (isNaN(time)) return dateStr;
    const diffSec = Math.floor((Date.now() - time) / 1000);

    if (diffSec < 60) return 'Vừa xong';
    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) return `${diffMin} phút trước`;
    const diffHours = Math.floor(diffMin / 60);
    if (diffHours < 24) return `${diffHours} giờ trước`;
    const diffDays = Math.floor(diffHours / 24);
    if (diffDays === 1) return 'Hôm qua';
    if (diffDays < 7) return `${diffDays} ngày trước`;
    return new Date(time).toLocaleDateString('vi-VN', { timeZone: 'Asia/Ho_Chi_Minh' });
  }

  getCategoryMeta(cat: string): { label: string; icon: string; badgeClass: string } {
    const map: Record<string, { label: string; icon: string; badgeClass: string }> = {
      orders: { label: 'Đơn hàng', icon: 'fas fa-briefcase', badgeClass: 'cat-orders' },
      students: { label: 'Học viên', icon: 'fas fa-user-graduate', badgeClass: 'cat-students' },
      documents: { label: 'Tài liệu', icon: 'fas fa-file-pdf', badgeClass: 'cat-docs' },
      tasks: { label: 'Công việc', icon: 'fas fa-list-check', badgeClass: 'cat-tasks' },
      staff: { label: 'Nhân sự', icon: 'fas fa-users-gear', badgeClass: 'cat-staff' },
      system: { label: 'Hệ thống', icon: 'fas fa-shield-halved', badgeClass: 'cat-system' },
    };
    return map[cat] || { label: 'Hệ thống', icon: 'fas fa-bell', badgeClass: 'cat-system' };
  }

  getPriorityMeta(p: string): { label: string; badgeClass: string; icon: string } {
    const map: Record<string, { label: string; badgeClass: string; icon: string }> = {
      high: { label: 'Khẩn cấp', badgeClass: 'prio-high', icon: 'fas fa-circle-exclamation' },
      medium: { label: 'Quan trọng', badgeClass: 'prio-med', icon: 'fas fa-triangle-exclamation' },
      low: { label: 'Tiêu chuẩn', badgeClass: 'prio-low', icon: 'fas fa-circle-info' },
    };
    return map[p] || { label: 'Tiêu chuẩn', badgeClass: 'prio-low', icon: 'fas fa-circle-info' };
  }

  getTaskStatusMeta(status: string): { label: string; badgeClass: string } {
    const map: Record<string, { label: string; badgeClass: string }> = {
      chua_thuc_hien: { label: 'Chưa thực hiện', badgeClass: 'task-not-started' },
      dang_thuc_hien: { label: 'Đang thực hiện', badgeClass: 'task-in-progress' },
      hoan_thanh: { label: 'Đã hoàn thành', badgeClass: 'task-completed' },
    };
    return map[status] || { label: 'Chưa thực hiện', badgeClass: 'task-not-started' };
  }
}
