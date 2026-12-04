<?php
declare(strict_types=1);

$tempStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'viejap-order-seq-test-' . bin2hex(random_bytes(4));
if (!is_dir($tempStorage)) {
    mkdir($tempStorage, 0777, true);
}
putenv("VIEJAP_ADMIN_STORAGE={$tempStorage}");

require_once __DIR__ . '/../public/api/admin/_orders.php';

function assert_same_val(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "[FAIL] {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

function numbers_by_code(array $orders): array
{
    $out = [];
    foreach ($orders as $o) {
        $out[(string) ($o['orderCode'] ?? $o['id'])] = $o['displayNumber'] ?? null;
    }
    return $out;
}

try {
    // Seed initial clean empty file so we control timestamps precisely
    admin_job_order_save_file([]);

    // 1. Tạo bản nháp -> không có số thứ tự
    $draft = admin_job_order_create([
        'orderCode' => 'SEQ-DRAFT',
        'title' => 'Đơn nháp chưa đăng',
        'category' => 'thuc-tap-sinh',
        'status' => 'draft',
        'description' => 'Mô tả bản nháp',
    ]);
    assert_same_val(null, $draft['displayNumber'], 'Draft order has null displayNumber');

    // 2. Tạo đơn Đang tuyển 1 -> #1
    $pub1 = admin_job_order_create([
        'orderCode' => 'SEQ-PUB-1',
        'title' => 'Đơn tuyển 1',
        'category' => 'co-khi',
        'status' => 'published',
        'description' => 'Mô tả 1',
    ]);
    assert_same_val(1, $pub1['displayNumber'], 'First published order gets #1');

    // 3. Tạo đơn Đang tuyển 2 -> thành #1, đơn cũ thành #2
    $pub2 = admin_job_order_create([
        'orderCode' => 'SEQ-PUB-2',
        'title' => 'Đơn tuyển 2',
        'category' => 'xay-dung',
        'status' => 'published',
        'description' => 'Mô tả 2',
    ]);
    assert_same_val(1, $pub2['displayNumber'], 'Newest published order becomes #1');
    $map = numbers_by_code(admin_job_orders_list(true, false));
    assert_same_val(1, $map['SEQ-PUB-2'], 'List shows SEQ-PUB-2 as #1');
    assert_same_val(2, $map['SEQ-PUB-1'], 'List shifts SEQ-PUB-1 to #2');
    assert_same_val(null, $map['SEQ-DRAFT'], 'List keeps SEQ-DRAFT unassigned');

    // 4. Xuất bản đơn nháp -> thành #1, đẩy các đơn kia lên #2, #3
    $publishedDraft = admin_job_order_update($draft['id'], ['status' => 'published']);
    assert_same_val(1, $publishedDraft['displayNumber'] ?? null, 'Publishing draft grants #1');
    $map = numbers_by_code(admin_job_orders_list(true, false));
    assert_same_val(1, $map['SEQ-DRAFT'], 'SEQ-DRAFT now #1');
    assert_same_val(2, $map['SEQ-PUB-2'], 'SEQ-PUB-2 shifted to #2');
    assert_same_val(3, $map['SEQ-PUB-1'], 'SEQ-PUB-1 shifted to #3');

    // 5. Chỉnh sửa tiêu đề đơn #3 -> không làm nhảy số thứ tự
    $edited3 = admin_job_order_update($pub1['id'], ['title' => 'Đơn tuyển 1 (Đã sửa tiêu đề)']);
    assert_same_val(3, $edited3['displayNumber'] ?? null, 'Editing published order preserves displayNumber #3');

    // 6. Xóa mềm đơn #2 (SEQ-PUB-2) vào Thùng rác -> #3 tự động dồn thành #2
    $trashed = admin_job_order_move_to_trash($pub2['id'], 'Tester');
    assert_same_val(true, $trashed, 'Move #2 to trash succeeds');
    $map = numbers_by_code(admin_job_orders_list(true, false));
    assert_same_val(1, $map['SEQ-DRAFT'], 'After deleting #2, #1 stays #1');
    assert_same_val(2, $map['SEQ-PUB-1'], 'After deleting #2, old #3 automatically becomes #2');
    assert_same_val(false, array_key_exists('SEQ-PUB-2', $map), 'Trashed order is excluded from active list');

    // 7. Khôi phục SEQ-PUB-2 từ Thùng rác -> quay lại chuỗi và đánh số lại liền mạch
    $restored = admin_job_order_restore($pub2['id'], 'Tester');
    assert_same_val('published', $restored['status'] ?? null, 'Restored order returns to published status');
    $map = numbers_by_code(admin_job_orders_list(true, false));
    assert_same_val(1, $map['SEQ-DRAFT'], 'After restore, SEQ-DRAFT is #1');
    assert_same_val(2, $map['SEQ-PUB-2'], 'After restore, SEQ-PUB-2 returns to #2');
    assert_same_val(3, $map['SEQ-PUB-1'], 'After restore, SEQ-PUB-1 shifts back to #3');

    // 8. Chuyển SEQ-DRAFT về Bản nháp -> các đơn còn lại dồn lên #1, #2
    admin_job_order_update($draft['id'], ['status' => 'draft']);
    $map = numbers_by_code(admin_job_orders_list(true, false));
    assert_same_val(null, $map['SEQ-DRAFT'], 'Reverted draft loses displayNumber');
    assert_same_val(1, $map['SEQ-PUB-2'], 'After unpublishing #1, SEQ-PUB-2 becomes #1');
    assert_same_val(2, $map['SEQ-PUB-1'], 'After unpublishing #1, SEQ-PUB-1 becomes #2');

    echo "\n=> ORDER NUMBERING LIFECYCLE TEST: 100% PASS\n";
} finally {
    // Cleanup temporary test directory
    if (is_dir($tempStorage)) {
        foreach (glob($tempStorage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tempStorage);
    }
}
