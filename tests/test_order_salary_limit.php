<?php
declare(strict_types=1);

$tempStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'viejap-order-salary-test-' . bin2hex(random_bytes(4));
if (!is_dir($tempStorage)) {
    mkdir($tempStorage, 0777, true);
}
putenv("VIEJAP_ADMIN_STORAGE={$tempStorage}");

require_once __DIR__ . '/../public/api/admin/_orders.php';

function assert_eq(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "[FAIL] {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

function run_php_snippet(string $storageDir, string $snippet): string
{
    $ordersPath = realpath(__DIR__ . '/../public/api/admin/_orders.php');
    $code = sprintf(
        'putenv(%s); require %s; %s',
        var_export("VIEJAP_ADMIN_STORAGE={$storageDir}", true),
        var_export($ordersPath, true),
        $snippet
    );

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([PHP_BINARY, '-r', $code], $descriptors, $pipes);
    if (!is_resource($process)) {
        fwrite(STDERR, "[FAIL] Could not launch PHP subprocess\n");
        exit(1);
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return trim((string) $stdout . ($stderr ? "\n" . $stderr : ''));
}

try {
    admin_job_order_save_file([]);

    // 1. Vietnamese multibyte length check
    $sample = 'Lương cơ bản: 1.049 yên/giờ';
    assert_eq(27, admin_job_order_text_length($sample), 'Unicode UTF-8 length matches 27 characters');

    // 2. Boundary 40 Vietnamese characters succeeds
    $fortyChars = 'Lương cơ bản: 195.000 Yên/tháng cố định!';
    assert_eq(40, admin_job_order_text_length($fortyChars), 'Exact 40-char Vietnamese sample length = 40');

    $validOrder = admin_job_order_create([
        'orderCode' => 'SAL-OK',
        'title' => 'Đơn chuẩn mức lương 40 ký tự',
        'category' => 'co-khi',
        'status' => 'published',
        'basicSalary' => $fortyChars,
        'description' => 'Mô tả đơn hợp lệ',
    ]);
    assert_eq($fortyChars, $validOrder['basicSalary'], 'Published order accepts 40 characters');
    assert_eq($fortyChars, $validOrder['salary'], 'Salary mirrors valid basicSalary');

    // 3. Reject 41+ characters when creating order
    $tooLong = 'Lương cơ bản: 195.000 Yên/tháng (đã gồm+)'; // 41 characters
    assert_eq(41, admin_job_order_text_length($tooLong), 'Oversized sample length = 41');

    $rejectOutput = run_php_snippet(
        $tempStorage,
        sprintf(
            'admin_job_order_create(["title" => "Over", "category" => "co-khi", "status" => "published", "basicSalary" => %s, "description" => "Desc"]);',
            var_export($tooLong, true)
        )
    );
    $rejectJson = json_decode($rejectOutput, true);
    if (!is_array($rejectJson) || !str_contains((string) ($rejectJson['message'] ?? ''), '41/40') || !str_contains((string) ($rejectJson['message'] ?? ''), 'tối ưu nội dung')) {
        fwrite(STDERR, "[FAIL] Expected 422 JSON optimization message, got: {$rejectOutput}\n");
        exit(1);
    }
    echo "[PASS] Backend rejects 41-char salary creation with optimization message\n";

    // 4. Reject updating draft/published order to > 40 chars
    $updateOutput = run_php_snippet(
        $tempStorage,
        sprintf(
            'admin_job_order_update(%s, ["salary" => %s]);',
            var_export($validOrder['id'], true),
            var_export($tooLong . ' thêm chữ', true)
        )
    );
    $updateJson = json_decode($updateOutput, true);
    if (!is_array($updateJson) || !str_contains((string) ($updateJson['message'] ?? ''), 'tối ưu nội dung')) {
        fwrite(STDERR, "[FAIL] Expected 422 JSON optimization message on update, got: {$updateOutput}\n");
        exit(1);
    }
    echo "[PASS] Backend rejects oversized salary on update\n";

    echo "\n=> ORDER SALARY LIMIT TEST: 100% PASS\n";
} finally {
    foreach (glob($tempStorage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tempStorage);
}
