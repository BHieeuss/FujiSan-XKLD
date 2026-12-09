<?php
declare(strict_types=1);

$tempStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'viejap-tasks-test-' . bin2hex(random_bytes(4));
if (!is_dir($tempStorage)) {
    mkdir($tempStorage, 0777, true);
}
putenv("VIEJAP_ADMIN_STORAGE={$tempStorage}");

require_once __DIR__ . '/../public/api/admin/_notifications.php';
require_once __DIR__ . '/../public/api/admin/_rbac.php';

function assert_task_eq(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "[FAIL] {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

function assert_task_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$label}: assertion was false\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

try {
    // 1. Tạo nhân viên mới trong Users RBAC -> phải tự xuất hiện ngay trong admin_staff_list()
    $staffUser1 = admin_user_create([
        'username' => 'nv.hieu',
        'fullName' => 'Phạm Minh Hiếu',
        'email' => 'hieu.pham@viejap.com',
        'phone' => '0901112233',
        'password' => 'Pass123456',
        'roleId' => 'admissions_officer',
        'department' => 'Phòng Tuyển Sinh',
        'status' => 'active',
    ], 'admin');

    $staffUser2 = admin_user_create([
        'username' => 'nv.linh',
        'fullName' => 'Đỗ Thùy Linh',
        'email' => 'linh.do@viejap.com',
        'phone' => '0904445566',
        'password' => 'Pass123456',
        'roleId' => 'document_specialist',
        'department' => 'Phòng Hồ Sơ',
        'status' => 'active',
    ], 'admin');

    $staffList = admin_staff_list();
    $foundStaffIds = array_column($staffList, 'id');
    assert_task_true(in_array($staffUser1['id'], $foundStaffIds, true), 'New user nv.hieu automatically appears in admin_staff_list()');
    assert_task_true(in_array($staffUser2['id'], $foundStaffIds, true), 'New user nv.linh automatically appears in admin_staff_list()');

    $today = date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $yesterday = date('Y-m-d', strtotime('-2 days'));

    // 2. Tạo công việc trong ngày với nhiều nhân viên thực
    $taskToday = admin_task_create([
        'title' => 'Gọi điện xác nhận lịch khám sức khỏe',
        'description' => 'Liên hệ nhóm học viên đợt tháng 12 để xác nhận hồ sơ.',
        'assignedUserIds' => [$staffUser1['id'], $staffUser2['id']],
        'startDate' => $today,
        'endDate' => '', // Không bắt buộc ngày kết thúc (việc 1 ngày)
    ]);
    assert_task_eq('chua_thuc_hien', $taskToday['status'], 'New task defaults to chua_thuc_hien');
    assert_task_eq(0, $taskToday['progressPercent'], 'New task defaults to 0%');
    assert_task_eq(null, $taskToday['endDate'], 'Single-day task keeps endDate as null');
    assert_task_eq(2, count($taskToday['assignees']), 'Multi-assignee task preserves both real staff IDs');
    assert_task_eq(false, $taskToday['isOverdue'], 'Today task is not overdue');

    // 3. Tạo công việc kéo dài quá hạn (từ quá khứ đến hôm qua)
    $taskOverdue = admin_task_create([
        'title' => 'Nộp báo cáo đối chiếu hồ sơ tuần trước',
        'assignedUserIds' => [$staffUser1['id']],
        'startDate' => date('Y-m-d', strtotime('-5 days')),
        'endDate' => $yesterday,
        'status' => 'dang_thuc_hien',
        'progressPercent' => 40,
    ]);
    assert_task_eq(true, $taskOverdue['isOverdue'], 'Past incomplete task is flagged isOverdue=true');
    assert_task_eq('dang_thuc_hien', $taskOverdue['status'], 'In-progress task status matches');

    // 4. Cập nhật tiến độ trực tiếp -> tự chuyển trạng thái và ghi completedAt
    $progUpdated = admin_task_update($taskToday['id'], ['progressPercent' => 65]);
    assert_task_eq('dang_thuc_hien', $progUpdated['status'] ?? '', 'Updating progress to 65% auto-sets status to dang_thuc_hien');
    assert_task_eq(null, $progUpdated['completedAt'] ?? null, 'In-progress task keeps completedAt null');

    $completed = admin_task_update($taskToday['id'], ['progressPercent' => 100]);
    assert_task_eq('hoan_thanh', $completed['status'] ?? '', 'Updating progress to 100% auto-sets status to hoan_thanh');
    assert_task_true(!empty($completed['completedAt']), 'Completed task records completedAt timestamp');

    // 5. Lọc theo ngày hôm nay / theo nhân viên / quá hạn
    $todayTasks = admin_tasks_list(['viewScope' => 'today', 'date' => $today]);
    assert_task_eq(1, count($todayTasks), 'Today view returns task for today');
    $tomorrowTasks = admin_tasks_list(['viewScope' => 'today', 'date' => $tomorrow]);
    assert_task_eq(0, count($tomorrowTasks), 'Single-day task does not spill into tomorrow');
    $overdueList = admin_tasks_list(['status' => 'overdue']);
    assert_task_eq(1, count($overdueList), 'Overdue filter finds exact overdue task');

    // 6. Khóa nhân viên (locked) -> công việc cũ vẫn giữ nguyên dữ liệu nhưng đánh dấu isActive=false
    admin_user_toggle_status($staffUser1['id'], 'admin');
    $hydratedTasks = admin_tasks_list(['status' => 'all']);
    $foundOverdue = null;
    foreach ($hydratedTasks as $ht) {
        if ($ht['id'] === $taskOverdue['id']) {
            $foundOverdue = $ht;
        }
    }
    assert_task_true($foundOverdue !== null, 'Locked staff task remains intact');
    assert_task_eq('Phạm Minh Hiếu', $foundOverdue['assignedToName'], 'Locked staff name preserved on existing task');
    assert_task_eq(false, $foundOverdue['assignees'][0]['isActive'], 'Locked staff flag isActive=false hydrated on task');

    // 6b. Kiểm tra thứ tự sắp xếp theo thời gian gần nhất ở trên cùng
    $farPast = date('Y-m-d', strtotime('-37 days'));
    $taskFarPast = admin_task_create([
        'title' => 'Việc cũ quá hạn 37 ngày',
        'assignedUserIds' => [$staffUser2['id']],
        'startDate' => $farPast,
        'endDate' => $farPast,
    ]);
    $sortedIds = array_column(admin_tasks_list(['status' => 'all']), 'id');
    assert_task_eq($taskToday['id'], $sortedIds[0] ?? '', 'Nearest task (today) ranks first at top');
    assert_task_eq($taskOverdue['id'], $sortedIds[1] ?? '', '2-day-ago task ranks second');
    assert_task_eq($taskFarPast['id'], $sortedIds[2] ?? '', '37-day-ago task ranks below closer tasks');
    admin_task_delete($taskFarPast['id']);

    // 7. Kiểm tra RBAC + User Override DENY + DataScope
    $sessionHieu = ['username' => 'nv.hieu'];
    // Mở khóa lại để kiểm tra quyền
    admin_user_toggle_status($staffUser1['id'], 'admin');
    $calcHieu = admin_user_effective_permissions($staffUser1);
    assert_task_eq('assigned', $calcHieu['dataScope'], 'admissions_officer has assigned dataScope');

    $taskForOnlyLinh = admin_task_create([
        'title' => 'Việc riêng của Đỗ Thùy Linh',
        'assignedUserIds' => [$staffUser2['id']],
        'startDate' => $today,
    ]);
    $scopedForHieu = admin_tasks_filter_by_user_scope(admin_tasks_list(), admin_user_find_by_username('nv.hieu'));
    $hieuTaskIds = array_column($scopedForHieu, 'id');
    assert_task_true(in_array($taskOverdue['id'], $hieuTaskIds, true), 'Assigned scope includes task assigned to nv.hieu');
    assert_task_true(!in_array($taskForOnlyLinh['id'], $hieuTaskIds, true), 'Assigned scope excludes task only assigned to nv.linh');

    // Override DENY tasks.delete cho nv.hieu dù role có tasks.manage
    admin_user_override_save($staffUser1['id'], [
        'allowPermissions' => [],
        'denyPermissions' => ['tasks.delete'],
    ], 'admin');
    assert_task_eq(false, admin_has_permission_with_fallbacks($sessionHieu, 'tasks.delete', ['tasks.manage']), 'Explicit DENY on tasks.delete overrides legacy tasks.manage');
    assert_task_eq(true, admin_has_permission_with_fallbacks($sessionHieu, 'tasks.update_progress', ['tasks.manage']), 'Unblocked tasks.update_progress inherits via tasks.manage');

    // 8. Xóa công việc
    $deleted = admin_task_delete($taskForOnlyLinh['id']);
    assert_task_true($deleted !== null && admin_task_find($taskForOnlyLinh['id']) === null, 'Deleted task is removed from store');

    echo "\n=> TASKS & REAL STAFF WORKFLOW TEST: 100% PASS\n";
} finally {
    if (is_dir($tempStorage)) {
        foreach (glob($tempStorage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tempStorage);
    }
}
