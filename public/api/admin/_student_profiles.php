<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

function admin_student_profiles_database(): ?PDO
{
    return admin_database();
}

function admin_student_profiles_file_path(): string
{
    return admin_storage_directory() . DIRECTORY_SEPARATOR . 'student-profiles.json';
}

function admin_student_files_directory(string $profileId): string
{
    $dir = admin_storage_directory() . DIRECTORY_SEPARATOR . 'student-files' . DIRECTORY_SEPARATOR . $profileId;
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Không thể tạo thư mục lưu trữ file học viên.');
    }
    return $dir;
}

function admin_student_files_delete_directory(string $profileId): void
{
    $dir = admin_storage_directory() . DIRECTORY_SEPARATOR . 'student-files' . DIRECTORY_SEPARATOR . $profileId;
    if (!is_dir($dir)) {
        return;
    }
    $items = array_diff(scandir($dir) ?: [], ['.', '..']);
    foreach ($items as $item) {
        $itemPath = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_file($itemPath)) {
            @unlink($itemPath);
        }
    }
    @rmdir($dir);
}

function admin_student_profile_generate_code(): string
{
    $prefix = 'HV-' . date('ym');
    $suffix = strtoupper(bin2hex(random_bytes(2)));
    return $prefix . '-' . $suffix;
}

function admin_student_profile_generate_id(): string
{
    return sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
}

function admin_student_profiles_load_file(): array
{
    $path = admin_student_profiles_file_path();
    if (!is_file($path)) {
        return [];
    }

    $raw = file_get_contents($path);
    if ($raw === false) {
        return [];
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function admin_student_profiles_save_file(array $profiles): void
{
    admin_write_json_file(admin_student_profiles_file_path(), array_values($profiles));
}

function admin_student_safe_datetime(?string $value, ?string $fallback = null): ?string
{
    $raw = trim((string) $value);
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return $fallback;
    }

    try {
        $dt = new DateTimeImmutable($raw);
        return $dt->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return $fallback;
    }
}

function admin_student_safe_status(?string $status): string
{
    $st = trim((string) $status);
    $valid = ['tiep_nhan', 'dang_xu_ly', 'hoan_tat', 'tam_dung', 'trash'];
    return in_array($st, $valid, true) ? $st : 'tiep_nhan';
}

function admin_student_profiles_table_columns(PDO $database): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $cols = [];
    try {
        $stmt = $database->query('SHOW COLUMNS FROM student_profiles');
        if ($stmt) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $field = strtolower((string) ($row['Field'] ?? ''));
                if ($field !== '') {
                    $cols[$field] = true;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[student_profiles SHOW COLUMNS error] ' . $e->getMessage());
    }

    $cache = $cols;
    return $cols;
}

function admin_student_profiles_db_upsert(PDO $database, array $profile): void
{
    $now = date('Y-m-d H:i:s');
    $createdAt = admin_student_safe_datetime((string) ($profile['createdAt'] ?? ''), $now) ?? $now;
    $updatedAt = admin_student_safe_datetime((string) ($profile['updatedAt'] ?? ''), $now) ?? $now;
    $submittedAt = !empty($profile['submittedAt'])
        ? admin_student_safe_datetime((string) $profile['submittedAt'], $createdAt)
        : $createdAt;
    $deletedAt = !empty($profile['deletedAt'])
        ? admin_student_safe_datetime((string) $profile['deletedAt'], null)
        : null;

    $dataValue = $profile['data'] ?? [];
    $dataJson = is_string($dataValue)
        ? $dataValue
        : (json_encode($dataValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

    $allValues = [
        'id'                  => mb_substr(trim((string) ($profile['id'] ?? '')), 0, 36),
        'student_code'        => mb_substr(trim((string) ($profile['studentCode'] ?? '')), 0, 32),
        'full_name'           => mb_substr(trim((string) ($profile['fullName'] ?? '')), 0, 120),
        'birth_date'          => mb_substr(trim((string) ($profile['birthDate'] ?? '')), 0, 20),
        'phone'               => mb_substr(trim((string) ($profile['phone'] ?? '')), 0, 30),
        'id_number'           => mb_substr(trim((string) ($profile['idNumber'] ?? '')), 0, 30),
        'address'             => (string) ($profile['address'] ?? ''),
        'data_json'           => $dataJson,
        'status'              => mb_substr(admin_student_safe_status((string) ($profile['status'] ?? 'tiep_nhan')), 0, 32),
        'progress_percent'    => (int) ($profile['progressPercent'] ?? 45),
        'registration_code'   => mb_substr(trim((string) ($profile['registrationCode'] ?? '')), 0, 32),
        'assigned_to'         => mb_substr(trim((string) ($profile['assignedTo'] ?? '')), 0, 64),
        'assigned_staff_name' => mb_substr(trim((string) ($profile['assignedStaffName'] ?? '')), 0, 120),
        'notes'               => (string) ($profile['notes'] ?? ''),
        'deleted_at'          => $deletedAt,
        'previous_status'     => !empty($profile['previousStatus']) ? mb_substr((string) $profile['previousStatus'], 0, 32) : null,
        'submitted_at'        => $submittedAt,
        'created_at'          => $createdAt,
        'updated_at'          => $updatedAt,
    ];

    $existingCols = admin_student_profiles_table_columns($database);
    if (empty($existingCols)) {
        // Fallback tối giản với các cột gốc của bảng student_profiles
        $existingCols = [
            'id' => true, 'student_code' => true, 'full_name' => true, 'birth_date' => true,
            'phone' => true, 'id_number' => true, 'address' => true, 'data_json' => true,
            'status' => true, 'created_at' => true, 'updated_at' => true,
        ];
    }

    $cols = [];
    $params = [];
    $bindValues = [];
    $updateClauses = [];

    foreach ($allValues as $col => $val) {
        if (!isset($existingCols[$col])) {
            continue;
        }
        $cols[] = $col;
        $params[] = ':' . $col;
        $bindValues[$col] = $val;
        if ($col !== 'id' && $col !== 'created_at') {
            $updateClauses[] = "{$col} = VALUES({$col})";
        }
    }

    if (empty($cols)) {
        return;
    }

    $sql = 'INSERT INTO student_profiles (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $params) . ')'
        . (!empty($updateClauses) ? ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updateClauses) : '');

    $stmt = $database->prepare($sql);
    $stmt->execute($bindValues);
}

/**
 * Tự động đối soát và đồng bộ các mã đăng ký học viên đã gửi (submitted/used)
 * nhưng chưa có bản ghi tương ứng trong danh sách hồ sơ học viên (cả hoạt động lẫn thùng rác).
 */
function admin_student_profiles_reconcile_submitted_codes(array &$jsonProfiles, ?PDO $database): bool
{
    $codesPath = admin_storage_directory() . DIRECTORY_SEPARATOR . 'student-registration-codes.json';
    if (!is_file($codesPath)) {
        return false;
    }

    $rawCodes = @file_get_contents($codesPath);
    $codes = $rawCodes !== false ? json_decode($rawCodes, true) : null;
    if (!is_array($codes) || empty($codes)) {
        return false;
    }

    // Tạo bảng tra cứu tất cả hồ sơ đang tồn tại (cả hoạt động và trong thùng rác) để tránh ghi trùng hoặc phục sinh hồ sơ đã xóa
    $knownById = [];
    $knownByCode = [];
    $knownByRegCode = [];

    foreach ($jsonProfiles as $p) {
        $pId = (string) ($p['id'] ?? '');
        $pCode = (string) ($p['studentCode'] ?? '');
        $pReg = (string) ($p['registrationCode'] ?? '');
        if ($pId !== '') $knownById[$pId] = true;
        if ($pCode !== '') $knownByCode[$pCode] = true;
        if ($pReg !== '') $knownByRegCode[$pReg] = true;
    }

    if ($database !== null) {
        try {
            $cols = admin_student_profiles_table_columns($database);
            $selectParts = ['id', 'student_code'];
            if (isset($cols['registration_code'])) {
                $selectParts[] = 'registration_code';
            }
            $stmt = $database->query('SELECT ' . implode(', ', $selectParts) . ' FROM student_profiles');
            if ($stmt) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $rId = (string) ($row['id'] ?? '');
                    $rCode = (string) ($row['student_code'] ?? '');
                    $rReg = (string) ($row['registration_code'] ?? '');
                    if ($rId !== '') $knownById[$rId] = true;
                    if ($rCode !== '') $knownByCode[$rCode] = true;
                    if ($rReg !== '') $knownByRegCode[$rReg] = true;
                }
            }
        } catch (Throwable) {}
    }

    $profilesChanged = false;
    $codesChanged = false;

    foreach ($codes as &$c) {
        $cStatus = (string) ($c['status'] ?? '');
        $cProg = (string) ($c['progressStatus'] ?? '');
        if ($cStatus !== 'used' && $cProg !== 'submitted') {
            continue;
        }

        // Bỏ qua mã mẫu mặc định nếu chưa từng có dữ liệu nộp thực tế
        $codeRecordId = (string) ($c['id'] ?? '');
        if (str_starts_with($codeRecordId, 'src-sample-') && empty($c['draftData'])) {
            continue;
        }

        $linkedId = trim((string) ($c['studentId'] ?? ''));
        $linkedCode = trim((string) ($c['studentCode'] ?? ''));
        $regCode = trim((string) ($c['code'] ?? ''));

        if (
            ($linkedId !== '' && isset($knownById[$linkedId])) ||
            ($linkedCode !== '' && isset($knownByCode[$linkedCode])) ||
            ($regCode !== '' && isset($knownByRegCode[$regCode]))
        ) {
            continue;
        }

        // Phát hiện hồ sơ đã gửi qua mã đăng ký nhưng chưa được đồng bộ sang quản lý hồ sơ học viên -> Tự động khôi phục
        $draft = is_array($c['draftData'] ?? null) ? $c['draftData'] : [];
        $newId = $linkedId !== '' ? $linkedId : admin_student_profile_generate_id();
        $newStudentCode = $linkedCode !== '' ? $linkedCode : admin_student_profile_generate_code();
        $now = date('Y-m-d H:i:s');
        $submittedAt = admin_student_safe_datetime((string) ($c['submittedAt'] ?? $c['usedAt'] ?? $c['updatedAt'] ?? ''), $now) ?? $now;
        $createdAt = admin_student_safe_datetime((string) ($c['createdAt'] ?? ''), $submittedAt) ?? $submittedAt;

        $fullName = trim((string) ($draft['fullName'] ?? $c['studentName'] ?? 'Học viên VieJap'));
        $phone = trim((string) ($draft['phone'] ?? $c['phone'] ?? ''));
        $idNumber = trim((string) ($draft['idNumber'] ?? ''));
        $birthDate = trim((string) ($draft['birthDate'] ?? ''));
        $address = trim((string) ($draft['address'] ?? ''));

        if ($fullName !== '' && empty($draft['fullName'])) $draft['fullName'] = $fullName;
        if ($phone !== '' && empty($draft['phone'])) $draft['phone'] = $phone;

        $recoveredProfile = [
            'id' => $newId,
            'studentCode' => $newStudentCode,
            'registrationCode' => $regCode,
            'registrationCodeId' => $codeRecordId,
            'fullName' => $fullName,
            'birthDate' => $birthDate,
            'phone' => $phone,
            'idNumber' => $idNumber,
            'address' => $address,
            'status' => 'tiep_nhan',
            'progressPercent' => (int) ($c['progressPercent'] ?? 45),
            'assignedTo' => (string) ($c['assignedTo'] ?? ''),
            'assignedStaffName' => (string) ($c['assignedStaffName'] ?? ''),
            'notes' => (string) ($c['notes'] ?? ''),
            'submittedAt' => $submittedAt,
            'createdAt' => $submittedAt,
            'updatedAt' => $submittedAt,
            'deletedAt' => null,
            'previousStatus' => null,
            'files' => [],
            'data' => $draft,
            'auditLogs' => [
                [
                    'id' => admin_student_profile_generate_id(),
                    'action' => 'reconciled_from_code',
                    'actor' => $fullName,
                    'details' => "Hệ thống tự động đồng bộ hồ sơ đã nộp qua mã đăng ký {$regCode}.",
                    'createdAt' => $submittedAt,
                ],
            ],
        ];

        $jsonProfiles[] = $recoveredProfile;
        $knownById[$newId] = true;
        $knownByCode[$newStudentCode] = true;
        if ($regCode !== '') $knownByRegCode[$regCode] = true;
        $profilesChanged = true;

        if ($linkedId !== $newId || $linkedCode !== $newStudentCode) {
            $c['studentId'] = $newId;
            $c['studentCode'] = $newStudentCode;
            $codesChanged = true;
        }

        if ($database !== null) {
            try {
                admin_student_profiles_db_upsert($database, $recoveredProfile);
            } catch (Throwable $e) {
                error_log('[Reconcile code -> DB error] ' . $e->getMessage());
            }
        }
    }
    unset($c);

    if ($codesChanged) {
        try {
            admin_write_json_file($codesPath, array_values($codes));
        } catch (Throwable) {}
    }

    return $profilesChanged;
}

function admin_student_profiles_purge_expired_trash(): int
{
    $now = time();
    $expiredThreshold = $now - (30 * 86400); // 30 ngày tự động xóa vĩnh viễn
    $expiredDateStr = date('Y-m-d H:i:s', $expiredThreshold);
    $purgedCount = 0;

    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $stmt = $database->prepare(
                "SELECT id, full_name FROM student_profiles WHERE status = 'trash' AND deleted_at IS NOT NULL AND deleted_at <= :threshold"
            );
            $stmt->execute(['threshold' => $expiredDateStr]);
            $expiredRows = $stmt->fetchAll();

            foreach ($expiredRows as $row) {
                $profileId = (string) $row['id'];
                $fullName = (string) $row['full_name'];

                admin_student_files_delete_directory($profileId);

                $delFiles = $database->prepare('DELETE FROM student_profile_files WHERE profile_id = :id');
                $delFiles->execute(['id' => $profileId]);

                $delLogs = $database->prepare('DELETE FROM student_profile_audit_logs WHERE profile_id = :id');
                $delLogs->execute(['id' => $profileId]);

                $delProfile = $database->prepare('DELETE FROM student_profiles WHERE id = :id');
                $delProfile->execute(['id' => $profileId]);

                $purgedCount++;

                try {
                    require_once __DIR__ . '/_bootstrap.php';
                    admin_activity_log_create([
                        'actorName' => 'Hệ thống tự động',
                        'actorRole' => 'Hệ thống',
                        'action' => 'Tự động xóa vĩnh viễn hồ sơ quá hạn 30 ngày',
                        'targetType' => 'student',
                        'targetId' => $profileId,
                        'targetName' => $fullName,
                        'details' => "Hồ sơ của học viên {$fullName} đã nằm trong thùng rác quá 30 ngày nên hệ thống đã tự động dọn dẹp vĩnh viễn.",
                    ]);
                } catch (Throwable) {}
            }
        } catch (Throwable) {}
    }

    // Purge in JSON file fallback
    try {
        $profiles = admin_student_profiles_load_file();
        $remaining = [];
        $jsonPurged = 0;
        foreach ($profiles as $p) {
            $isTrash = ($p['status'] ?? '') === 'trash';
            $delAt = !empty($p['deletedAt']) ? strtotime((string) $p['deletedAt']) : 0;
            if ($isTrash && $delAt > 0 && $delAt <= $expiredThreshold) {
                admin_student_files_delete_directory((string) $p['id']);
                $jsonPurged++;
                continue;
            }
            $remaining[] = $p;
        }
        if ($jsonPurged > 0) {
            admin_student_profiles_save_file($remaining);
            if ($database === null) {
                $purgedCount = $jsonPurged;
            }
        }
    } catch (Throwable) {}

    return $purgedCount;
}

function admin_student_profiles_trash_count(): int
{
    $database = admin_student_profiles_database();
    $seenTrash = [];

    if ($database !== null) {
        try {
            $stmt = $database->query("SELECT id FROM student_profiles WHERE status = 'trash'");
            if ($stmt) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $seenTrash[(string) $row['id']] = true;
                }
            }
        } catch (Throwable) {}
    }

    $profiles = admin_student_profiles_load_file();
    foreach ($profiles as $p) {
        $id = (string) ($p['id'] ?? '');
        if ($id === '') continue;
        if (($p['status'] ?? '') === 'trash') {
            $seenTrash[$id] = true;
        } elseif (isset($seenTrash[$id])) {
            // Nếu bản JSON mới hơn cho thấy đã khôi phục từ thùng rác -> không tính là đang ở thùng rác
            unset($seenTrash[$id]);
        }
    }
    return count($seenTrash);
}

function admin_student_profile_matches_filters(array $p, string $status, string $search, string $fromDate, string $toDate): bool
{
    $pStatus = admin_student_safe_status((string) ($p['status'] ?? 'tiep_nhan'));

    if ($status === 'trash') {
        if ($pStatus !== 'trash') return false;
    } else {
        if ($pStatus === 'trash') return false;
        if ($status !== '' && $status !== 'all' && $pStatus !== $status) {
            return false;
        }
    }

    if ($search !== '') {
        $matched = mb_stripos((string) ($p['fullName'] ?? ''), $search) !== false
            || mb_stripos((string) ($p['phone'] ?? ''), $search) !== false
            || mb_stripos((string) ($p['studentCode'] ?? ''), $search) !== false
            || mb_stripos((string) ($p['idNumber'] ?? ''), $search) !== false
            || mb_stripos((string) ($p['registrationCode'] ?? ''), $search) !== false;
        if (!$matched) return false;
    }

    $createdAt = admin_student_safe_datetime((string) ($p['submittedAt'] ?? $p['createdAt'] ?? ''), '') ?? '';
    if ($fromDate !== '' && substr($createdAt, 0, 10) < $fromDate) {
        return false;
    }
    if ($toDate !== '' && substr($createdAt, 0, 10) > $toDate) {
        return false;
    }

    return true;
}

function admin_student_profile_format_summary(array $p): array
{
    $now = date('Y-m-d H:i:s');
    $createdAt = admin_student_safe_datetime((string) ($p['createdAt'] ?? ''), $now) ?? $now;
    $updatedAt = admin_student_safe_datetime((string) ($p['updatedAt'] ?? ''), $createdAt) ?? $createdAt;
    $submittedAt = admin_student_safe_datetime((string) ($p['submittedAt'] ?? ''), $createdAt) ?? $createdAt;
    $deletedAt = !empty($p['deletedAt']) ? admin_student_safe_datetime((string) $p['deletedAt'], null) : null;
    $daysRemaining = $deletedAt !== null ? max(0, 30 - (int) floor((time() - strtotime($deletedAt)) / 86400)) : null;

    return [
        'id' => (string) ($p['id'] ?? ''),
        'studentCode' => (string) ($p['studentCode'] ?? ''),
        'fullName' => (string) ($p['fullName'] ?? ''),
        'birthDate' => (string) ($p['birthDate'] ?? ''),
        'phone' => (string) ($p['phone'] ?? ''),
        'idNumber' => (string) ($p['idNumber'] ?? ''),
        'address' => (string) ($p['address'] ?? ''),
        'status' => admin_student_safe_status((string) ($p['status'] ?? 'tiep_nhan')),
        'progressPercent' => isset($p['progressPercent']) ? (int) $p['progressPercent'] : 45,
        'registrationCode' => (string) ($p['registrationCode'] ?? ''),
        'assignedTo' => (string) ($p['assignedTo'] ?? ''),
        'assignedStaffName' => (string) ($p['assignedStaffName'] ?? ''),
        'deletedAt' => $deletedAt,
        'previousStatus' => !empty($p['previousStatus']) ? (string) $p['previousStatus'] : null,
        'daysRemaining' => $daysRemaining,
        'submittedAt' => $submittedAt,
        'createdAt' => $createdAt,
        'updatedAt' => $updatedAt,
        'files' => array_map(static fn($f) => [
            'id' => (string) ($f['id'] ?? ''),
            'fileType' => (string) ($f['fileType'] ?? 'document'),
            'version' => (int) ($f['version'] ?? 1),
            'fileName' => (string) ($f['fileName'] ?? ''),
            'fileSize' => (int) ($f['fileSize'] ?? 0),
            'createdAt' => admin_student_safe_datetime((string) ($f['createdAt'] ?? ''), $createdAt) ?? $createdAt,
        ], $p['files'] ?? []),
    ];
}

function admin_student_profiles_list(array $filters = []): array
{
    // 1. Tự động quét và dọn sạch hồ sơ thùng rác quá 30 ngày
    admin_student_profiles_purge_expired_trash();

    $search = trim((string) ($filters['search'] ?? ''));
    $status = trim((string) ($filters['status'] ?? 'all'));
    $fromDate = trim((string) ($filters['from_date'] ?? ''));
    $toDate = trim((string) ($filters['to_date'] ?? ''));
    $sort = strtolower(trim((string) ($filters['sort'] ?? 'newest')));

    $database = admin_student_profiles_database();

    // 2. Nạp danh sách JSON và tự động đối soát khôi phục nếu có mã đăng ký đã nộp chưa xuất hiện trong hồ sơ
    $jsonProfiles = admin_student_profiles_load_file();
    if (admin_student_profiles_reconcile_submitted_codes($jsonProfiles, $database)) {
        try {
            admin_student_profiles_save_file($jsonProfiles);
        } catch (Throwable $e) {
            error_log('[admin_student_profiles_list save reconciled error]: ' . $e->getMessage());
        }
    }

    $jsonById = [];
    $jsonByCode = [];
    foreach ($jsonProfiles as $jp) {
        $jId = (string) ($jp['id'] ?? '');
        $jCode = (string) ($jp['studentCode'] ?? '');
        if ($jId !== '') $jsonById[$jId] = $jp;
        if ($jCode !== '') $jsonByCode[$jCode] = $jp;
    }

    $dbProfilesMap = [];
    $results = [];

    if ($database !== null) {
        try {
            $cols = admin_student_profiles_table_columns($database);
            $hasCol = static fn(string $col): bool => empty($cols) || isset($cols[$col]);

            $conditions = [];
            $params = [];

            if ($search !== '') {
                $searchConds = ['full_name LIKE :s1', 'phone LIKE :s2', 'student_code LIKE :s3', 'id_number LIKE :s4'];
                $searchWildcard = '%' . $search . '%';
                $params['s1'] = $searchWildcard;
                $params['s2'] = $searchWildcard;
                $params['s3'] = $searchWildcard;
                $params['s4'] = $searchWildcard;
                if ($hasCol('registration_code')) {
                    $searchConds[] = 'registration_code LIKE :s5';
                    $params['s5'] = $searchWildcard;
                }
                $conditions[] = '(' . implode(' OR ', $searchConds) . ')';
            }

            if ($status === 'trash') {
                $conditions[] = "status = 'trash'";
            } else {
                $conditions[] = "status != 'trash'";
                if ($status !== '' && $status !== 'all') {
                    $conditions[] = 'status = :status';
                    $params['status'] = $status;
                }
            }

            if ($fromDate !== '') {
                $conditions[] = 'created_at >= :from_date';
                $params['from_date'] = $fromDate . ' 00:00:00';
            }

            if ($toDate !== '') {
                $conditions[] = 'created_at <= :to_date';
                $params['to_date'] = $toDate . ' 23:59:59';
            }

            $selectFields = [
                'id', 'student_code', 'full_name', 'birth_date', 'phone', 'id_number', 'address', 'status',
                'created_at', 'updated_at',
            ];
            foreach (['progress_percent', 'registration_code', 'assigned_to', 'assigned_staff_name', 'deleted_at', 'previous_status', 'submitted_at'] as $optCol) {
                if ($hasCol($optCol)) {
                    $selectFields[] = $optCol;
                }
            }

            $sql = 'SELECT ' . implode(', ', $selectFields) . ' FROM student_profiles';
            if (!empty($conditions)) {
                $sql .= ' WHERE ' . implode(' AND ', $conditions);
            }

            $orderDir = $sort === 'oldest' ? 'ASC' : 'DESC';
            $sql .= $hasCol('submitted_at')
                ? " ORDER BY COALESCE(submitted_at, created_at) {$orderDir}, updated_at {$orderDir}"
                : " ORDER BY updated_at {$orderDir}, created_at {$orderDir}";

            $stmt = $database->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();

            $nowFallback = date('Y-m-d H:i:s');
            foreach ($rows as $row) {
                $profileId = (string) $row['id'];
                $studentCode = (string) ($row['student_code'] ?? '');
                $dbUpdated = admin_student_safe_datetime((string) ($row['updated_at'] ?? ''), $nowFallback) ?? $nowFallback;

                // Kiểm tra nếu bản ghi JSON mới hơn bản ghi MySQL (do lỗi DB trước đây) -> ưu tiên dùng JSON & đồng bộ ngược lại DB
                $jsonCandidate = $jsonById[$profileId] ?? ($studentCode !== '' ? ($jsonByCode[$studentCode] ?? null) : null);
                if ($jsonCandidate !== null) {
                    $jsonUpdated = admin_student_safe_datetime((string) ($jsonCandidate['updatedAt'] ?? ''), '') ?? '';
                    if ($jsonUpdated > $dbUpdated) {
                        try {
                            admin_student_profiles_db_upsert($database, $jsonCandidate);
                        } catch (Throwable) {}
                        $dbProfilesMap[$profileId] = true;
                        if ($studentCode !== '') $dbProfilesMap[$studentCode] = true;
                        if (admin_student_profile_matches_filters($jsonCandidate, $status, $search, $fromDate, $toDate)) {
                            $results[] = admin_student_profile_format_summary($jsonCandidate);
                        }
                        continue;
                    }
                }

                $files = [];
                try {
                    $filesStmt = $database->prepare(
                        'SELECT id, file_type, version, file_name, file_size, created_at FROM student_profile_files WHERE profile_id = :profile_id ORDER BY version DESC'
                    );
                    $filesStmt->execute(['profile_id' => $profileId]);
                    $files = $filesStmt->fetchAll();
                } catch (Throwable) {}

                $createdAt = admin_student_safe_datetime((string) ($row['created_at'] ?? ''), $nowFallback) ?? $nowFallback;
                $submittedAt = !empty($row['submitted_at'])
                    ? (admin_student_safe_datetime((string) $row['submitted_at'], $createdAt) ?? $createdAt)
                    : $createdAt;
                $deletedAt = !empty($row['deleted_at']) ? admin_student_safe_datetime((string) $row['deleted_at'], null) : null;
                $daysRemaining = $deletedAt !== null ? max(0, 30 - (int) floor((time() - strtotime($deletedAt)) / 86400)) : null;

                $item = [
                    'id' => $profileId,
                    'studentCode' => $studentCode,
                    'fullName' => (string) ($row['full_name'] ?? ''),
                    'birthDate' => (string) ($row['birth_date'] ?? ''),
                    'phone' => (string) ($row['phone'] ?? ''),
                    'idNumber' => (string) ($row['id_number'] ?? ''),
                    'address' => (string) ($row['address'] ?? ''),
                    'status' => admin_student_safe_status((string) ($row['status'] ?? 'tiep_nhan')),
                    'progressPercent' => isset($row['progress_percent']) ? (int) $row['progress_percent'] : 45,
                    'registrationCode' => (string) ($row['registration_code'] ?? ''),
                    'assignedTo' => (string) ($row['assigned_to'] ?? ''),
                    'assignedStaffName' => (string) ($row['assigned_staff_name'] ?? ''),
                    'deletedAt' => $deletedAt,
                    'previousStatus' => !empty($row['previous_status']) ? (string) $row['previous_status'] : null,
                    'daysRemaining' => $daysRemaining,
                    'submittedAt' => $submittedAt,
                    'createdAt' => $createdAt,
                    'updatedAt' => $dbUpdated,
                    'files' => array_map(static fn($f) => [
                        'id' => (string) $f['id'],
                        'fileType' => (string) $f['file_type'],
                        'version' => (int) $f['version'],
                        'fileName' => (string) $f['file_name'],
                        'fileSize' => (int) $f['file_size'],
                        'createdAt' => admin_student_safe_datetime((string) ($f['created_at'] ?? ''), $createdAt) ?? $createdAt,
                    ], $files),
                ];

                $results[] = $item;
                $dbProfilesMap[$profileId] = true;
                if ($studentCode !== '') $dbProfilesMap[$studentCode] = true;
            }
        } catch (Throwable $e) {
            error_log('[admin_student_profiles_list DB Error]: ' . $e->getMessage());
        }
    }

    // 3. Hợp nhất toàn bộ bản ghi chỉ có trong JSON (hoặc mới khôi phục) & backfill sang MySQL
    foreach ($jsonProfiles as $p) {
        $pId = (string) ($p['id'] ?? '');
        $pCode = (string) ($p['studentCode'] ?? '');

        if ($pId !== '' && empty($dbProfilesMap[$pId]) && empty($dbProfilesMap[$pCode])) {
            if ($database !== null) {
                try {
                    admin_student_profiles_db_upsert($database, $p);
                } catch (Throwable $e) {
                    error_log('[Backfill to DB Error]: ' . $e->getMessage());
                }
            }

            if (admin_student_profile_matches_filters($p, $status, $search, $fromDate, $toDate)) {
                $results[] = admin_student_profile_format_summary($p);
            }
            $dbProfilesMap[$pId] = true;
            if ($pCode !== '') $dbProfilesMap[$pCode] = true;
        }
    }

    // 4. Sắp xếp theo thời gian nộp/cập nhật mới nhất
    usort($results, static function ($a, $b) use ($sort) {
        $aPrimary = max((string) ($a['submittedAt'] ?? ''), (string) ($a['createdAt'] ?? ''));
        $bPrimary = max((string) ($b['submittedAt'] ?? ''), (string) ($b['createdAt'] ?? ''));
        $c = strcmp($aPrimary, $bPrimary);
        if ($c === 0) {
            $c = strcmp((string) ($a['updatedAt'] ?? ''), (string) ($b['updatedAt'] ?? ''));
        }
        return $sort === 'oldest' ? $c : -$c;
    });

    return $results;
}

function admin_student_profile_find(string $id): ?array
{
    $id = trim($id);
    if ($id === '') {
        return null;
    }

    // Kiểm tra bản JSON trước để sẵn sàng so sánh nếu JSON mới hơn DB
    $jsonMatch = null;
    $profiles = admin_student_profiles_load_file();
    foreach ($profiles as $p) {
        if (($p['id'] ?? '') === $id || ($p['studentCode'] ?? '') === $id || ($p['registrationCode'] ?? '') === $id) {
            $jsonMatch = $p;
            break;
        }
    }

    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $cols = admin_student_profiles_table_columns($database);
            $hasRegCol = empty($cols) || isset($cols['registration_code']);
            if ($hasRegCol) {
                $stmt = $database->prepare('SELECT * FROM student_profiles WHERE id = :id OR student_code = :student_code OR registration_code = :reg_code LIMIT 1');
                $stmt->execute(['id' => $id, 'student_code' => $id, 'reg_code' => $id]);
            } else {
                $stmt = $database->prepare('SELECT * FROM student_profiles WHERE id = :id OR student_code = :student_code LIMIT 1');
                $stmt->execute(['id' => $id, 'student_code' => $id]);
            }
            $row = $stmt->fetch();
            if (is_array($row)) {
                $nowFallback = date('Y-m-d H:i:s');
                $realId = (string) $row['id'];
                $dbUpdated = admin_student_safe_datetime((string) ($row['updated_at'] ?? ''), $nowFallback) ?? $nowFallback;

                // Nếu JSON mới hơn MySQL thì ưu tiên dùng JSON
                if ($jsonMatch !== null) {
                    $jsonUpdated = admin_student_safe_datetime((string) ($jsonMatch['updatedAt'] ?? ''), '') ?? '';
                    if ($jsonUpdated > $dbUpdated) {
                        $delAt = !empty($jsonMatch['deletedAt']) ? admin_student_safe_datetime((string) $jsonMatch['deletedAt'], null) : null;
                        $jsonMatch['daysRemaining'] = $delAt !== null ? max(0, 30 - (int) floor((time() - strtotime($delAt)) / 86400)) : null;
                        $jsonMatch['createdAt'] = admin_student_safe_datetime((string) ($jsonMatch['createdAt'] ?? ''), $nowFallback) ?? $nowFallback;
                        $jsonMatch['updatedAt'] = $jsonUpdated;
                        $jsonMatch['submittedAt'] = admin_student_safe_datetime((string) ($jsonMatch['submittedAt'] ?? ''), $jsonMatch['createdAt']) ?? $jsonMatch['createdAt'];
                        return $jsonMatch;
                    }
                }

                $filesStmt = $database->prepare(
                    'SELECT * FROM student_profile_files WHERE profile_id = :profile_id ORDER BY file_type ASC, version DESC'
                );
                $filesStmt->execute(['profile_id' => $realId]);
                $files = $filesStmt->fetchAll();

                $logsStmt = $database->prepare(
                    'SELECT * FROM student_profile_audit_logs WHERE profile_id = :profile_id ORDER BY created_at DESC'
                );
                $logsStmt->execute(['profile_id' => $realId]);
                $logs = $logsStmt->fetchAll();

                $formData = json_decode((string) $row['data_json'], true);
                $createdAt = admin_student_safe_datetime((string) ($row['created_at'] ?? ''), $nowFallback) ?? $nowFallback;
                $submittedAt = !empty($row['submitted_at'])
                    ? (admin_student_safe_datetime((string) $row['submitted_at'], $createdAt) ?? $createdAt)
                    : $createdAt;
                $deletedAt = !empty($row['deleted_at']) ? admin_student_safe_datetime((string) $row['deleted_at'], null) : null;

                return [
                    'id' => $realId,
                    'studentCode' => (string) $row['student_code'],
                    'fullName' => (string) $row['full_name'],
                    'birthDate' => (string) $row['birth_date'],
                    'phone' => (string) $row['phone'],
                    'idNumber' => (string) $row['id_number'],
                    'address' => (string) $row['address'],
                    'status' => admin_student_safe_status((string) $row['status']),
                    'progressPercent' => isset($row['progress_percent']) ? (int) $row['progress_percent'] : 45,
                    'registrationCode' => (string) ($row['registration_code'] ?? ''),
                    'assignedTo' => (string) ($row['assigned_to'] ?? ''),
                    'assignedStaffName' => (string) ($row['assigned_staff_name'] ?? ''),
                    'notes' => (string) ($row['notes'] ?? ''),
                    'deletedAt' => $deletedAt,
                    'previousStatus' => !empty($row['previous_status']) ? (string) $row['previous_status'] : null,
                    'daysRemaining' => $deletedAt !== null ? max(0, 30 - (int) floor((time() - strtotime($deletedAt)) / 86400)) : null,
                    'submittedAt' => $submittedAt,
                    'createdAt' => $createdAt,
                    'updatedAt' => $dbUpdated,
                    'data' => is_array($formData) ? $formData : [],
                    'files' => array_map(static fn($f) => [
                        'id' => (string) $f['id'],
                        'fileType' => (string) $f['file_type'],
                        'version' => (int) $f['version'],
                        'fileName' => (string) $f['file_name'],
                        'fileSize' => (int) $f['file_size'],
                        'mimeType' => (string) $f['mime_type'],
                        'createdAt' => admin_student_safe_datetime((string) ($f['created_at'] ?? ''), $createdAt) ?? $createdAt,
                    ], $files),
                    'auditLogs' => array_map(static fn($l) => [
                        'id' => (string) $l['id'],
                        'action' => (string) $l['action'],
                        'actor' => (string) $l['actor'],
                        'details' => (string) $l['details'],
                        'createdAt' => admin_student_safe_datetime((string) ($l['created_at'] ?? ''), $createdAt) ?? $createdAt,
                    ], $logs),
                ];
            }
        } catch (Throwable $e) {
            error_log('[admin_student_profile_find DB Error]: ' . $e->getMessage());
        }
    }

    // JSON file fallback - if not found in DB or DB is null, check JSON!
    if ($jsonMatch !== null) {
        $nowFallback = date('Y-m-d H:i:s');
        $delAt = !empty($jsonMatch['deletedAt']) ? admin_student_safe_datetime((string) $jsonMatch['deletedAt'], null) : null;
        $jsonMatch['daysRemaining'] = $delAt !== null ? max(0, 30 - (int) floor((time() - strtotime($delAt)) / 86400)) : null;
        $jsonMatch['createdAt'] = admin_student_safe_datetime((string) ($jsonMatch['createdAt'] ?? ''), $nowFallback) ?? $nowFallback;
        $jsonMatch['updatedAt'] = admin_student_safe_datetime((string) ($jsonMatch['updatedAt'] ?? ''), $jsonMatch['createdAt']) ?? $jsonMatch['createdAt'];
        $jsonMatch['submittedAt'] = admin_student_safe_datetime((string) ($jsonMatch['submittedAt'] ?? ''), $jsonMatch['createdAt']) ?? $jsonMatch['createdAt'];
        return $jsonMatch;
    }

    return null;
}

function admin_student_profile_create(array $payload, array $initialFiles = []): array
{
    return admin_student_profile_upsert_submission(
        '',
        $payload,
        $initialFiles,
        'Học viên',
        'Đăng ký nộp hồ sơ sơ yếu lý lịch trực tuyến.'
    );
}

/**
 * Kiểm tra liệu hai hồ sơ có thực sự là cùng một học viên khi đối chiếu bằng SĐT hoặc CCCD
 */
function admin_student_profile_same_identity(array $existing, string $fullName, string $idNumber): bool
{
    $existingIdNum = trim((string) ($existing['idNumber'] ?? $existing['id_number'] ?? ''));
    if ($idNumber !== '' && $existingIdNum !== '' && strlen($idNumber) >= 6 && strlen($existingIdNum) >= 6) {
        return $idNumber === $existingIdNum;
    }
    $existingName = mb_strtolower(trim((string) ($existing['fullName'] ?? $existing['full_name'] ?? '')));
    $targetName = mb_strtolower(trim($fullName));
    if ($targetName !== '' && $existingName !== '' && $targetName !== $existingName) {
        return false;
    }
    return true;
}

/**
 * Authoritative unified submission handler for student profiles:
 * - Matches existing profile across BOTH stores (JSON and MySQL) safely without hijacking unrelated or trashed records
 * - Prevents duplicate student profiles
 * - Restores from trash if explicitly linked by ID or registrationCode
 * - Performs dual persistence (Schema-adaptive MySQL + JSON file fallback)
 * - Returns the saved profile
 */
function admin_student_profile_upsert_submission(
    string $targetProfileId,
    array $profileData,
    array $filesToSave,
    string $actor = 'Học viên',
    string $actionDetails = 'Nộp hồ sơ trực tuyến qua website.'
): array
{
    $now = date('Y-m-d H:i:s');
    $fullName = trim((string) ($profileData['fullName'] ?? ''));
    $phone = trim((string) ($profileData['phone'] ?? ''));
    $idNumber = trim((string) ($profileData['idNumber'] ?? ''));
    $birthDate = trim((string) ($profileData['birthDate'] ?? ''));
    $address = trim((string) ($profileData['address'] ?? ''));
    $progressPercent = isset($profileData['progressPercent']) ? (int) $profileData['progressPercent'] : 45;
    $registrationCode = trim((string) ($profileData['registrationCode'] ?? ''));
    $registrationCodeId = trim((string) ($profileData['registrationCodeId'] ?? ''));
    $assignedTo = trim((string) ($profileData['assignedTo'] ?? ''));
    $assignedStaffName = trim((string) ($profileData['assignedStaffName'] ?? ''));
    $notes = trim((string) ($profileData['notes'] ?? ''));

    $data = $profileData['data'] ?? [];
    if (is_string($data)) {
        $decoded = json_decode($data, true);
        $data = is_array($decoded) ? $decoded : [];
    }
    if ($fullName !== '' && empty($data['fullName'])) $data['fullName'] = $fullName;
    if ($phone !== '' && empty($data['phone'])) $data['phone'] = $phone;
    if ($idNumber !== '' && empty($data['idNumber'])) $data['idNumber'] = $idNumber;
    if ($birthDate !== '' && empty($data['birthDate'])) $data['birthDate'] = $birthDate;
    if ($address !== '' && empty($data['address'])) $data['address'] = $address;

    // 1. Check existing in JSON file
    $allProfiles = admin_student_profiles_load_file();
    $foundIndex = -1;

    // Priority 1: Match explicitly by targetProfileId (e.g. supplement code or pre-linked)
    if ($targetProfileId !== '') {
        foreach ($allProfiles as $idx => $p) {
            if (($p['id'] ?? '') === $targetProfileId || ($p['studentCode'] ?? '') === $targetProfileId) {
                $foundIndex = $idx;
                break;
            }
        }
    }

    // Priority 2: Match by registrationCode / registrationCodeId
    if ($foundIndex === -1 && ($registrationCode !== '' || $registrationCodeId !== '')) {
        foreach ($allProfiles as $idx => $p) {
            $pReg = (string) ($p['registrationCode'] ?? '');
            $pRegId = (string) ($p['registrationCodeId'] ?? '');
            if (($registrationCode !== '' && $pReg === $registrationCode) || ($registrationCodeId !== '' && $pRegId === $registrationCodeId)) {
                $foundIndex = $idx;
                break;
            }
        }
    }

    // Priority 3: Match non-trash profile by CCCD/CMND (chỉ khớp CCCD có ít nhất 6 ký tự hoặc trùng họ tên để tránh gộp dữ liệu thử nghiệm ngắn như "123")
    if ($foundIndex === -1 && $idNumber !== '') {
        foreach ($allProfiles as $idx => $p) {
            if (($p['status'] ?? '') === 'trash') {
                continue;
            }
            $pIdNum = trim((string) ($p['idNumber'] ?? ''));
            if ($pIdNum !== '' && $pIdNum === $idNumber) {
                if (strlen($idNumber) >= 6 || mb_strtolower(trim((string) ($p['fullName'] ?? ''))) === mb_strtolower($fullName)) {
                    $foundIndex = $idx;
                    break;
                }
            }
        }
    }

    // Priority 4: Match non-trash profile by phone (chỉ khớp nếu SĐT >= 7 ký tự và không mâu thuẫn CCCD/Họ tên)
    if ($foundIndex === -1 && strlen($phone) >= 7) {
        foreach ($allProfiles as $idx => $p) {
            if (($p['status'] ?? '') === 'trash') {
                continue;
            }
            $pPhone = trim((string) ($p['phone'] ?? ''));
            if ($pPhone !== '' && $pPhone === $phone && admin_student_profile_same_identity($p, $fullName, $idNumber)) {
                $foundIndex = $idx;
                break;
            }
        }
    }

    // 2. Also check MySQL database for existing profile
    $database = admin_student_profiles_database();
    $dbExisting = null;
    if ($database !== null) {
        try {
            $cols = admin_student_profiles_table_columns($database);
            $hasCol = static fn(string $c): bool => empty($cols) || isset($cols[$c]);
            $mConds = [];
            $mParams = [];
            if ($targetProfileId !== '') {
                $mConds[] = '(id = :m_id OR student_code = :m_code)';
                $mParams['m_id'] = $targetProfileId;
                $mParams['m_code'] = $targetProfileId;
            }
            if ($registrationCode !== '' && $hasCol('registration_code')) {
                $mConds[] = 'registration_code = :m_reg';
                $mParams['m_reg'] = $registrationCode;
            }
            if (strlen($idNumber) >= 6) {
                $mConds[] = "(id_number = :m_idnum AND status != 'trash')";
                $mParams['m_idnum'] = $idNumber;
            }
            if (!empty($mConds)) {
                $mSql = 'SELECT id, student_code, full_name, id_number, created_at FROM student_profiles WHERE ' . implode(' OR ', $mConds) . ' LIMIT 1';
                $mStmt = $database->prepare($mSql);
                $mStmt->execute($mParams);
                $row = $mStmt->fetch();
                if (is_array($row)) {
                    $dbExisting = $row;
                }
            }
        } catch (Throwable $e) {
            error_log('[admin_student_profile_upsert_submission DB Match Error]: ' . $e->getMessage());
        }
    }

    $isUpdate = ($foundIndex !== -1 || $dbExisting !== null);
    if ($foundIndex !== -1) {
        $profileId = (string) $allProfiles[$foundIndex]['id'];
        $studentCode = (string) ($allProfiles[$foundIndex]['studentCode'] ?? ($dbExisting['student_code'] ?? admin_student_profile_generate_code()));
        $rawCreated = (string) ($allProfiles[$foundIndex]['createdAt'] ?? ($dbExisting['created_at'] ?? $now));
        $createdAt = admin_student_safe_datetime($rawCreated, $now) ?? $now;
    } elseif ($dbExisting !== null) {
        $profileId = (string) $dbExisting['id'];
        $studentCode = (string) $dbExisting['student_code'];
        $createdAt = admin_student_safe_datetime((string) ($dbExisting['created_at'] ?? ''), $now) ?? $now;
    } else {
        $profileId = $targetProfileId !== '' ? $targetProfileId : admin_student_profile_generate_id();
        $studentCode = admin_student_profile_generate_code();
        $createdAt = $now;
    }

    // Prepare files array
    $preparedFiles = [];
    foreach ($filesToSave as $f) {
        $preparedFiles[] = [
            'id' => $f['id'] ?? admin_student_profile_generate_id(),
            'fileType' => $f['fileType'],
            'version' => (int) ($f['version'] ?? 1),
            'fileName' => $f['fileName'],
            'filePath' => $f['filePath'] ?? '',
            'fileSize' => (int) ($f['fileSize'] ?? 0),
            'mimeType' => $f['mimeType'] ?? '',
            'createdAt' => $now,
        ];
    }

    // Audit log
    $auditLogItem = [
        'id' => admin_student_profile_generate_id(),
        'action' => $isUpdate ? 'updated_submission' : 'created',
        'actor' => $actor ?: ($fullName ?: 'Học viên'),
        'details' => $actionDetails,
        'createdAt' => $now,
    ];

    if ($foundIndex !== -1) {
        // Merge with existing files
        $existingFiles = $allProfiles[$foundIndex]['files'] ?? [];
        foreach ($preparedFiles as $newF) {
            $existingFiles[] = $newF;
        }

        $existingLogs = $allProfiles[$foundIndex]['auditLogs'] ?? [];
        $existingLogs[] = $auditLogItem;

        $allProfiles[$foundIndex]['fullName'] = $fullName ?: ($allProfiles[$foundIndex]['fullName'] ?? '');
        $allProfiles[$foundIndex]['birthDate'] = $birthDate ?: ($allProfiles[$foundIndex]['birthDate'] ?? '');
        $allProfiles[$foundIndex]['phone'] = $phone ?: ($allProfiles[$foundIndex]['phone'] ?? '');
        $allProfiles[$foundIndex]['idNumber'] = $idNumber ?: ($allProfiles[$foundIndex]['idNumber'] ?? '');
        $allProfiles[$foundIndex]['address'] = $address ?: ($allProfiles[$foundIndex]['address'] ?? '');
        $allProfiles[$foundIndex]['status'] = 'tiep_nhan'; // always active!
        $allProfiles[$foundIndex]['deletedAt'] = null; // restore from trash if mistakenly trashed
        $allProfiles[$foundIndex]['previousStatus'] = null;
        $allProfiles[$foundIndex]['progressPercent'] = $progressPercent;
        if ($registrationCode !== '') $allProfiles[$foundIndex]['registrationCode'] = $registrationCode;
        if ($registrationCodeId !== '') $allProfiles[$foundIndex]['registrationCodeId'] = $registrationCodeId;
        if ($assignedTo !== '') $allProfiles[$foundIndex]['assignedTo'] = $assignedTo;
        if ($assignedStaffName !== '') $allProfiles[$foundIndex]['assignedStaffName'] = $assignedStaffName;
        if ($notes !== '') $allProfiles[$foundIndex]['notes'] = $notes;
        $allProfiles[$foundIndex]['data'] = !empty($data) ? $data : ($allProfiles[$foundIndex]['data'] ?? []);
        $allProfiles[$foundIndex]['files'] = $existingFiles;
        $allProfiles[$foundIndex]['auditLogs'] = $existingLogs;
        $allProfiles[$foundIndex]['createdAt'] = $createdAt;
        $allProfiles[$foundIndex]['submittedAt'] = $now;
        $allProfiles[$foundIndex]['updatedAt'] = $now;

        $savedProfile = $allProfiles[$foundIndex];
    } else {
        $savedProfile = [
            'id' => $profileId,
            'studentCode' => $studentCode,
            'registrationCode' => $registrationCode,
            'registrationCodeId' => $registrationCodeId,
            'fullName' => $fullName,
            'birthDate' => $birthDate,
            'phone' => $phone,
            'idNumber' => $idNumber,
            'address' => $address,
            'status' => 'tiep_nhan',
            'progressPercent' => $progressPercent,
            'assignedTo' => $assignedTo,
            'assignedStaffName' => $assignedStaffName,
            'notes' => $notes,
            'submittedAt' => $now,
            'createdAt' => $createdAt,
            'updatedAt' => $now,
            'deletedAt' => null,
            'previousStatus' => null,
            'files' => $preparedFiles,
            'data' => $data,
            'auditLogs' => [$auditLogItem],
        ];
        $allProfiles[] = $savedProfile;
    }

    // Dual persistence: 1. Save to JSON file
    admin_student_profiles_save_file($allProfiles);

    // Dual persistence: 2. Save to MySQL with schema-adaptive upsert
    if ($database !== null) {
        try {
            admin_student_profiles_db_upsert($database, $savedProfile);

            // Insert new files into student_profile_files
            foreach ($preparedFiles as $file) {
                $fileStmt = $database->prepare(
                    'INSERT INTO student_profile_files (id, profile_id, file_type, version, file_name, file_path, file_size, mime_type, created_at)
                     VALUES (:id, :profile_id, :file_type, :version, :file_name, :file_path, :file_size, :mime_type, :created_at)
                     ON DUPLICATE KEY UPDATE
                         file_name = VALUES(file_name),
                         file_path = VALUES(file_path),
                         file_size = VALUES(file_size),
                         mime_type = VALUES(mime_type)'
                );
                $fileStmt->execute([
                    'id' => $file['id'],
                    'profile_id' => $profileId,
                    'file_type' => $file['fileType'],
                    'version' => $file['version'],
                    'file_name' => $file['fileName'],
                    'file_path' => $file['filePath'],
                    'file_size' => $file['fileSize'],
                    'mime_type' => $file['mimeType'],
                    'created_at' => $now,
                ]);
            }

            // Insert audit log
            $logStmt = $database->prepare(
                'INSERT INTO student_profile_audit_logs (id, profile_id, action, actor, details, created_at)
                 VALUES (:id, :profile_id, :action, :actor, :details, :created_at)'
            );
            $logStmt->execute([
                'id' => $auditLogItem['id'],
                'profile_id' => $profileId,
                'action' => $auditLogItem['action'],
                'actor' => mb_substr($auditLogItem['actor'], 0, 80),
                'details' => $auditLogItem['details'],
                'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            error_log('[Student Profile Dual Persistence Error]: ' . $e->getMessage());
        }
    }

    return $savedProfile;
}

/**
 * Backward compatible alias for student-form-submit.php
 */
function admin_student_profile_create_with_id(string $id, array $payload, array $initialFiles): array
{
    return admin_student_profile_upsert_submission(
        $id,
        $payload,
        $initialFiles,
        'Học viên',
        'Nộp hồ sơ sơ yếu lý lịch trực tuyến qua website.'
    );
}

function admin_student_profile_update(string $id, array $updates, string $actor = 'Admin'): ?array
{
    $now = date('Y-m-d H:i:s');
    $existing = admin_student_profile_find($id);
    if ($existing === null) {
        return null;
    }

    $changes = [];

    // Fields to update
    $status = isset($updates['status']) ? trim((string) $updates['status']) : $existing['status'];
    if ($status !== $existing['status']) {
        $changes[] = "Trạng thái: '{$existing['status']}' -> '{$status}'";
    }

    $fullName = isset($updates['fullName']) ? trim((string) $updates['fullName']) : $existing['fullName'];
    if ($fullName !== $existing['fullName']) {
        $changes[] = "Họ tên: '{$existing['fullName']}' -> '{$fullName}'";
    }

    $phone = isset($updates['phone']) ? trim((string) $updates['phone']) : $existing['phone'];
    if ($phone !== $existing['phone']) {
        $changes[] = "Số điện thoại: '{$existing['phone']}' -> '{$phone}'";
    }

    $birthDate = isset($updates['birthDate']) ? trim((string) $updates['birthDate']) : $existing['birthDate'];
    $idNumber = isset($updates['idNumber']) ? trim((string) $updates['idNumber']) : $existing['idNumber'];
    $address = isset($updates['address']) ? trim((string) $updates['address']) : $existing['address'];

    $assignedTo = isset($updates['assignedTo']) ? trim((string) $updates['assignedTo']) : ($existing['assignedTo'] ?? '');
    $assignedStaffName = isset($updates['assignedStaffName']) ? trim((string) $updates['assignedStaffName']) : ($existing['assignedStaffName'] ?? '');
    if ($assignedStaffName !== ($existing['assignedStaffName'] ?? '')) {
        $changes[] = "Phụ trách: '" . ($existing['assignedStaffName'] ?? 'Chưa phân công') . "' -> '{$assignedStaffName}'";
    }

    $data = isset($updates['data']) ? $updates['data'] : $existing['data'];
    if (isset($updates['data'])) {
        $changes[] = 'Cập nhật lại dữ liệu chi tiết sơ yếu lý lịch';
    }

    $details = !empty($changes) ? implode('; ', $changes) : 'Chỉnh sửa thông tin hồ sơ.';
    $logItem = [
        'id' => admin_student_profile_generate_id(),
        'action' => 'updated_info',
        'actor' => $actor,
        'details' => $details,
        'createdAt' => $now,
    ];

    // 1. Always persist update to JSON store first
    $profiles = admin_student_profiles_load_file();
    $foundInJson = false;
    foreach ($profiles as &$p) {
        if (($p['id'] ?? '') === $id) {
            $p['fullName'] = $fullName;
            $p['birthDate'] = $birthDate;
            $p['phone'] = $phone;
            $p['idNumber'] = $idNumber;
            $p['address'] = $address;
            $p['status'] = $status;
            $p['assignedTo'] = $assignedTo;
            $p['assignedStaffName'] = $assignedStaffName;
            $p['data'] = $data;
            $p['updatedAt'] = $now;
            $p['auditLogs'][] = $logItem;
            $foundInJson = true;
            break;
        }
    }
    unset($p);
    if (!$foundInJson) {
        $merged = $existing;
        $merged['fullName'] = $fullName;
        $merged['birthDate'] = $birthDate;
        $merged['phone'] = $phone;
        $merged['idNumber'] = $idNumber;
        $merged['address'] = $address;
        $merged['status'] = $status;
        $merged['assignedTo'] = $assignedTo;
        $merged['assignedStaffName'] = $assignedStaffName;
        $merged['data'] = $data;
        $merged['updatedAt'] = $now;
        $merged['auditLogs'][] = $logItem;
        $profiles[] = $merged;
    }
    admin_student_profiles_save_file($profiles);

    // 2. Persist to MySQL (with error resilience)
    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $updatedRecord = array_merge($existing, [
                'fullName' => $fullName,
                'birthDate' => $birthDate,
                'phone' => $phone,
                'idNumber' => $idNumber,
                'address' => $address,
                'status' => $status,
                'assignedTo' => $assignedTo,
                'assignedStaffName' => $assignedStaffName,
                'data' => $data,
                'updatedAt' => $now,
            ]);
            admin_student_profiles_db_upsert($database, $updatedRecord);

            $logStmt = $database->prepare(
                'INSERT INTO student_profile_audit_logs (id, profile_id, action, actor, details, created_at)
                 VALUES (:id, :profile_id, :action, :actor, :details, :created_at)'
            );
            $logStmt->execute([
                'id' => $logItem['id'],
                'profile_id' => $id,
                'action' => 'updated_info',
                'actor' => mb_substr($actor, 0, 80),
                'details' => $details,
                'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            error_log('[admin_student_profile_update DB Error]: ' . $e->getMessage());
        }
    }

    try {
        require_once __DIR__ . '/_notifications.php';
        $diff = [];
        if ($status !== $existing['status']) {
            $diff[] = ['field' => 'status', 'fieldLabel' => 'Trạng thái hồ sơ', 'before' => $existing['status'], 'after' => $status];
            admin_notification_create([
                'eventType' => 'student.status_changed',
                'category' => 'students',
                'title' => 'Trạng thái hồ sơ: ' . $fullName,
                'message' => 'Hồ sơ ' . ($existing['studentCode'] ?? '') . ' chuyển từ [' . $existing['status'] . '] sang [' . $status . '].',
                'actor' => ['id' => 'admin', 'name' => $actor, 'role' => 'Admin'],
                'target' => [
                    'type' => 'student',
                    'id' => $id,
                    'code' => $existing['studentCode'] ?? '',
                    'name' => $fullName,
                    'url' => '/quan-tri-viejap?section=students&id=' . $id,
                ],
                'priority' => ($status === 'can_bo_sung') ? 'high' : 'medium',
            ]);
        }
        if ($fullName !== $existing['fullName']) {
            $diff[] = ['field' => 'fullName', 'fieldLabel' => 'Họ và tên', 'before' => $existing['fullName'], 'after' => $fullName];
        }
        if ($phone !== $existing['phone']) {
            $diff[] = ['field' => 'phone', 'fieldLabel' => 'Số điện thoại', 'before' => $existing['phone'], 'after' => $phone];
        }
        if ($idNumber !== $existing['idNumber']) {
            $diff[] = ['field' => 'idNumber', 'fieldLabel' => 'Số CCCD/CMND', 'before' => $existing['idNumber'], 'after' => $idNumber];
        }
        if ($address !== $existing['address']) {
            $diff[] = ['field' => 'address', 'fieldLabel' => 'Địa chỉ', 'before' => $existing['address'], 'after' => $address];
        }
        if ($assignedStaffName !== ($existing['assignedStaffName'] ?? '')) {
            $diff[] = ['field' => 'assignedStaff', 'fieldLabel' => 'Cán bộ phụ trách', 'before' => $existing['assignedStaffName'] ?? 'Chưa phân công', 'after' => $assignedStaffName];
        }

        if (!empty($diff)) {
            admin_activity_log_create([
                'actorName' => $actor,
                'actorRole' => 'Quản trị viên',
                'action' => 'Cập nhật hồ sơ học viên ' . $fullName,
                'targetType' => 'student',
                'targetId' => $id,
                'targetName' => $fullName,
                'details' => $details,
                'changes' => $diff,
            ]);

            if ($status === $existing['status']) {
                admin_notification_create([
                    'eventType' => 'student.updated',
                    'category' => 'students',
                    'title' => 'Cập nhật hồ sơ: ' . $fullName,
                    'message' => 'Cán bộ ' . $actor . ' vừa cập nhật thông tin hồ sơ học viên ' . $fullName . ' (' . ($existing['studentCode'] ?? '') . ').',
                    'actor' => ['id' => 'admin', 'name' => $actor, 'role' => 'Admin'],
                    'target' => [
                        'type' => 'student',
                        'id' => $id,
                        'code' => $existing['studentCode'] ?? '',
                        'name' => $fullName,
                        'url' => '/quan-tri-viejap?section=students&id=' . $id,
                    ],
                    'priority' => 'low',
                ]);
            }
        }
    } catch (Throwable) {}

    return admin_student_profile_find($id);
}

function admin_student_profile_add_file_version(
    string $profileId,
    string $fileType,
    string $fileName,
    string $filePath,
    int $fileSize,
    string $mimeType,
    string $actor = 'Admin'
): ?array {
    $existing = admin_student_profile_find($profileId);
    if ($existing === null) {
        return null;
    }

    $currentMaxVersion = 0;
    foreach ($existing['files'] ?? [] as $f) {
        if (($f['fileType'] ?? '') === $fileType) {
            $currentMaxVersion = max($currentMaxVersion, (int) ($f['version'] ?? 1));
        }
    }
    $newVersion = $currentMaxVersion + 1;
    $now = date('Y-m-d H:i:s');
    $fileId = admin_student_profile_generate_id();
    $action = $fileType === 'excel' ? 'reexported_excel' : 'added_file';
    $details = $fileType === 'excel'
        ? "Xuất lại file Excel phiên bản v{$newVersion}: {$fileName}"
        : "Đính kèm thêm file {$fileName} (phiên bản v{$newVersion})";
    $logId = admin_student_profile_generate_id();

    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $stmt = $database->prepare(
                'INSERT INTO student_profile_files (id, profile_id, file_type, version, file_name, file_path, file_size, mime_type, created_at)
                 VALUES (:id, :profile_id, :file_type, :version, :file_name, :file_path, :file_size, :mime_type, :created_at)'
            );
            $stmt->execute([
                'id' => $fileId,
                'profile_id' => $profileId,
                'file_type' => $fileType,
                'version' => $newVersion,
                'file_name' => $fileName,
                'file_path' => $filePath,
                'file_size' => $fileSize,
                'mime_type' => $mimeType,
                'created_at' => $now,
            ]);

            $logStmt = $database->prepare(
                'INSERT INTO student_profile_audit_logs (id, profile_id, action, actor, details, created_at)
                 VALUES (:id, :profile_id, :action, :actor, :details, :created_at)'
            );
            $logStmt->execute([
                'id' => $logId,
                'profile_id' => $profileId,
                'action' => $action,
                'actor' => mb_substr($actor, 0, 80),
                'details' => $details,
                'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            error_log('[add_file_version DB error] ' . $e->getMessage());
        }
    }

    // Luôn cập nhật đồng bộ vào JSON file store
    $profiles = admin_student_profiles_load_file();
    $updatedJson = false;
    foreach ($profiles as &$p) {
        if (($p['id'] ?? '') === $profileId) {
            $p['files'][] = [
                'id' => $fileId,
                'fileType' => $fileType,
                'version' => $newVersion,
                'fileName' => $fileName,
                'filePath' => $filePath,
                'fileSize' => $fileSize,
                'mimeType' => $mimeType,
                'createdAt' => $now,
            ];
            $p['auditLogs'][] = [
                'id' => $logId,
                'action' => $action,
                'actor' => $actor,
                'details' => $details,
                'createdAt' => $now,
            ];
            $p['updatedAt'] = $now;
            $updatedJson = true;
            break;
        }
    }
    unset($p);
    if ($updatedJson) {
        admin_student_profiles_save_file($profiles);
    }

    try {
        require_once __DIR__ . '/_notifications.php';
        admin_notification_create([
            'eventType' => 'document.uploaded',
            'category' => 'documents',
            'title' => 'Tài liệu mới: ' . $existing['fullName'] . ' (v' . $newVersion . ')',
            'message' => 'Tải lên tệp ' . $fileName . ' (' . strtoupper($fileType) . ') cho học viên ' . $existing['fullName'] . '.',
            'actor' => ['id' => 'admin', 'name' => $actor, 'role' => 'Admin'],
            'target' => [
                'type' => 'student',
                'id' => $profileId,
                'code' => $existing['studentCode'] ?? '',
                'name' => $existing['fullName'],
                'url' => '/quan-tri-viejap?section=students&id=' . $profileId,
            ],
            'priority' => 'medium',
        ]);
        admin_activity_log_create([
            'actorName' => $actor,
            'actorRole' => 'Quản trị viên',
            'action' => 'Tải lên phiên bản tệp mới: ' . $fileName,
            'targetType' => 'student',
            'targetId' => $profileId,
            'targetName' => $existing['fullName'],
            'details' => 'Loại tệp: ' . strtoupper($fileType) . ' | Phiên bản: v' . $newVersion . ' | Kích thước: ' . round($fileSize / 1024) . ' KB.',
        ]);
    } catch (Throwable) {}

    return admin_student_profile_find($profileId);
}

function admin_student_profile_get_file_record(string $profileId, string $fileId): ?array
{
    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $stmt = $database->prepare(
                'SELECT * FROM student_profile_files WHERE id = :id AND profile_id = :profile_id LIMIT 1'
            );
            $stmt->execute(['id' => $fileId, 'profile_id' => $profileId]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                return $row;
            }
        } catch (Throwable) {}
    }

    $profiles = admin_student_profiles_load_file();
    foreach ($profiles as $p) {
        if (($p['id'] ?? '') === $profileId) {
            foreach ($p['files'] ?? [] as $f) {
                if (($f['id'] ?? '') === $fileId) {
                    return $f;
                }
            }
        }
    }
    return null;
}

function admin_student_profile_delete_file(string $profileId, string $fileId, string $actor = 'Admin'): ?array
{
    $existing = admin_student_profile_find($profileId);
    if ($existing === null) {
        return null;
    }

    $fileRecord = admin_student_profile_get_file_record($profileId, $fileId);
    if ($fileRecord === null) {
        return null;
    }

    $filePath = (string) ($fileRecord['file_path'] ?? $fileRecord['filePath'] ?? '');
    if ($filePath !== '' && is_file($filePath)) {
        @unlink($filePath);
    }

    $fileName = (string) ($fileRecord['file_name'] ?? $fileRecord['fileName'] ?? 'file');
    $fileType = (string) ($fileRecord['file_type'] ?? $fileRecord['fileType'] ?? 'document');
    $version = (int) ($fileRecord['version'] ?? 1);
    $now = date('Y-m-d H:i:s');
    $logId = admin_student_profile_generate_id();
    $details = "Đã xóa tệp {$fileName} (loại: {$fileType}, v{$version})";

    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $stmt = $database->prepare('DELETE FROM student_profile_files WHERE id = :id AND profile_id = :profile_id');
            $stmt->execute(['id' => $fileId, 'profile_id' => $profileId]);

            $logStmt = $database->prepare(
                'INSERT INTO student_profile_audit_logs (id, profile_id, action, actor, details, created_at)
                 VALUES (:id, :profile_id, :action, :actor, :details, :created_at)'
            );
            $logStmt->execute([
                'id' => $logId,
                'profile_id' => $profileId,
                'action' => 'deleted_file',
                'actor' => mb_substr($actor, 0, 80),
                'details' => $details,
                'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            error_log('[delete_file DB error] ' . $e->getMessage());
        }
    }

    // Luôn đồng bộ cập nhật vào JSON store
    $profiles = admin_student_profiles_load_file();
    $updatedJson = false;
    foreach ($profiles as &$p) {
        if (($p['id'] ?? '') === $profileId) {
            $filteredFiles = [];
            foreach ($p['files'] ?? [] as $f) {
                if (($f['id'] ?? '') !== $fileId) {
                    $filteredFiles[] = $f;
                }
            }
            $p['files'] = $filteredFiles;

            $p['auditLogs'][] = [
                'id' => $logId,
                'action' => 'deleted_file',
                'actor' => $actor,
                'details' => $details,
                'createdAt' => $now,
            ];
            $p['updatedAt'] = $now;
            $updatedJson = true;
            break;
        }
    }
    unset($p);
    if ($updatedJson) {
        admin_student_profiles_save_file($profiles);
    }

    try {
        require_once __DIR__ . '/_bootstrap.php';
        admin_activity_log_create([
            'actorName' => $actor,
            'actorRole' => 'Quản trị viên',
            'action' => 'Xóa tệp đính kèm: ' . $fileName,
            'targetType' => 'student',
            'targetId' => $profileId,
            'targetName' => $existing['fullName'],
            'details' => 'Xóa tệp: ' . $fileName . ' | Loại: ' . strtoupper($fileType) . ' | v' . $version,
        ]);
    } catch (Throwable) {}

    return admin_student_profile_find($profileId);
}

function admin_student_profile_move_to_trash(string $id, string $actor = 'Admin'): bool
{
    $existing = admin_student_profile_find($id);
    if ($existing === null) {
        return false;
    }

    if ($existing['status'] === 'trash') {
        return true; // Đã nằm trong thùng rác
    }

    $now = date('Y-m-d H:i:s');
    $previousStatus = $existing['status'];
    $fullName = $existing['fullName'];
    $studentCode = $existing['studentCode'];
    $logId = admin_student_profile_generate_id();

    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $cols = admin_student_profiles_table_columns($database);
            if (isset($cols['deleted_at'], $cols['previous_status'])) {
                $stmt = $database->prepare(
                    "UPDATE student_profiles SET status = 'trash', deleted_at = :deleted_at, previous_status = :previous_status, updated_at = :updated_at WHERE id = :id"
                );
                $stmt->execute([
                    'id' => $id,
                    'deleted_at' => $now,
                    'previous_status' => $previousStatus,
                    'updated_at' => $now,
                ]);
            } else {
                $stmt = $database->prepare(
                    "UPDATE student_profiles SET status = 'trash', updated_at = :updated_at WHERE id = :id"
                );
                $stmt->execute(['id' => $id, 'updated_at' => $now]);
            }

            $logStmt = $database->prepare(
                'INSERT INTO student_profile_audit_logs (id, profile_id, action, actor, details, created_at)
                 VALUES (:id, :profile_id, :action, :actor, :details, :created_at)'
            );
            $logStmt->execute([
                'id' => $logId,
                'profile_id' => $id,
                'action' => 'moved_to_trash',
                'actor' => mb_substr($actor, 0, 80),
                'details' => 'Chuyển hồ sơ vào thùng rác. Hệ thống sẽ tự động xóa vĩnh viễn sau 30 ngày.',
                'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            error_log('[move_to_trash DB error] ' . $e->getMessage());
        }
    }

    // JSON file fallback
    $profiles = admin_student_profiles_load_file();
    $foundJson = false;
    foreach ($profiles as &$p) {
        if (($p['id'] ?? '') === $id) {
            $p['previousStatus'] = $previousStatus;
            $p['status'] = 'trash';
            $p['deletedAt'] = $now;
            $p['updatedAt'] = $now;
            $p['auditLogs'][] = [
                'id' => $logId,
                'action' => 'moved_to_trash',
                'actor' => $actor,
                'details' => 'Chuyển hồ sơ vào thùng rác. Hệ thống sẽ tự động xóa vĩnh viễn sau 30 ngày.',
                'createdAt' => $now,
            ];
            $foundJson = true;
            break;
        }
    }
    unset($p);
    if (!$foundJson) {
        $existing['previousStatus'] = $previousStatus;
        $existing['status'] = 'trash';
        $existing['deletedAt'] = $now;
        $existing['updatedAt'] = $now;
        $profiles[] = $existing;
    }
    admin_student_profiles_save_file($profiles);

    try {
        require_once __DIR__ . '/_notifications.php';
        admin_notification_create([
            'eventType' => 'student.trashed',
            'category' => 'students',
            'title' => 'Chuyển hồ sơ vào thùng rác: ' . $fullName,
            'message' => "Cán bộ {$actor} đã chuyển hồ sơ học viên {$fullName} ({$studentCode}) vào thùng rác.",
            'actor' => ['id' => 'admin', 'name' => $actor, 'role' => 'Admin'],
            'target' => [
                'type' => 'student',
                'id' => $id,
                'code' => $studentCode,
                'name' => $fullName,
                'url' => '/quan-tri-viejap?section=students&status=trash',
            ],
            'priority' => 'medium',
        ]);
        admin_activity_log_create([
            'actorName' => $actor,
            'actorRole' => 'Quản trị viên',
            'action' => 'Chuyển hồ sơ học viên vào thùng rác',
            'targetType' => 'student',
            'targetId' => $id,
            'targetName' => $fullName,
            'details' => "Chuyển hồ sơ {$fullName} ({$studentCode}) vào thùng rác. Hệ thống sẽ tự động xóa sau 30 ngày.",
        ]);
    } catch (Throwable) {}

    return true;
}

function admin_student_profile_restore(string $id, string $actor = 'Admin'): ?array
{
    $existing = admin_student_profile_find($id);
    if ($existing === null) {
        return null;
    }

    $now = date('Y-m-d H:i:s');
    $restoreStatus = (!empty($existing['previousStatus']) && $existing['previousStatus'] !== 'trash')
        ? $existing['previousStatus']
        : 'tiep_nhan';
    $fullName = $existing['fullName'];
    $studentCode = $existing['studentCode'];
    $logId = admin_student_profile_generate_id();

    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $cols = admin_student_profiles_table_columns($database);
            if (isset($cols['deleted_at'], $cols['previous_status'])) {
                $stmt = $database->prepare(
                    'UPDATE student_profiles SET status = :status, deleted_at = NULL, previous_status = NULL, updated_at = :updated_at WHERE id = :id'
                );
            } else {
                $stmt = $database->prepare(
                    'UPDATE student_profiles SET status = :status, updated_at = :updated_at WHERE id = :id'
                );
            }
            $stmt->execute([
                'id' => $id,
                'status' => $restoreStatus,
                'updated_at' => $now,
            ]);

            $logStmt = $database->prepare(
                'INSERT INTO student_profile_audit_logs (id, profile_id, action, actor, details, created_at)
                 VALUES (:id, :profile_id, :action, :actor, :details, :created_at)'
            );
            $logStmt->execute([
                'id' => $logId,
                'profile_id' => $id,
                'action' => 'restored',
                'actor' => mb_substr($actor, 0, 80),
                'details' => "Khôi phục hồ sơ học viên từ thùng rác về trạng thái '{$restoreStatus}'.",
                'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            error_log('[restore DB error] ' . $e->getMessage());
        }
    }

    // JSON file fallback
    $profiles = admin_student_profiles_load_file();
    $foundJson = false;
    foreach ($profiles as &$p) {
        if (($p['id'] ?? '') === $id) {
            $p['status'] = $restoreStatus;
            $p['deletedAt'] = null;
            $p['previousStatus'] = null;
            $p['updatedAt'] = $now;
            $p['auditLogs'][] = [
                'id' => $logId,
                'action' => 'restored',
                'actor' => $actor,
                'details' => "Khôi phục hồ sơ học viên từ thùng rác về trạng thái '{$restoreStatus}'.",
                'createdAt' => $now,
            ];
            $foundJson = true;
            break;
        }
    }
    unset($p);
    if (!$foundJson) {
        $existing['status'] = $restoreStatus;
        $existing['deletedAt'] = null;
        $existing['previousStatus'] = null;
        $existing['updatedAt'] = $now;
        $profiles[] = $existing;
    }
    admin_student_profiles_save_file($profiles);

    try {
        require_once __DIR__ . '/_notifications.php';
        admin_notification_create([
            'eventType' => 'student.restored',
            'category' => 'students',
            'title' => 'Khôi phục hồ sơ: ' . $fullName,
            'message' => "Cán bộ {$actor} đã khôi phục hồ sơ học viên {$fullName} ({$studentCode}) về trạng thái hoạt động.",
            'actor' => ['id' => 'admin', 'name' => $actor, 'role' => 'Admin'],
            'target' => [
                'type' => 'student',
                'id' => $id,
                'code' => $studentCode,
                'name' => $fullName,
                'url' => '/quan-tri-viejap?section=students&id=' . $id,
            ],
            'priority' => 'low',
        ]);
        admin_activity_log_create([
            'actorName' => $actor,
            'actorRole' => 'Quản trị viên',
            'action' => 'Khôi phục hồ sơ học viên từ thùng rác',
            'targetType' => 'student',
            'targetId' => $id,
            'targetName' => $fullName,
            'details' => "Khôi phục hồ sơ {$fullName} ({$studentCode}) về trạng thái '{$restoreStatus}'.",
        ]);
    } catch (Throwable) {}

    return admin_student_profile_find($id);
}

function admin_student_profile_delete_permanent(string $id, string $actor = 'Admin'): bool
{
    $existing = admin_student_profile_find($id);
    if ($existing === null) {
        return false;
    }

    $fullName = $existing['fullName'];
    $studentCode = $existing['studentCode'];

    admin_student_files_delete_directory($id);

    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $delFiles = $database->prepare('DELETE FROM student_profile_files WHERE profile_id = :id');
            $delFiles->execute(['id' => $id]);

            $delLogs = $database->prepare('DELETE FROM student_profile_audit_logs WHERE profile_id = :id');
            $delLogs->execute(['id' => $id]);

            $delProf = $database->prepare('DELETE FROM student_profiles WHERE id = :id');
            $delProf->execute(['id' => $id]);
        } catch (Throwable $e) {
            error_log('[delete_permanent DB error] ' . $e->getMessage());
        }
    }

    // JSON file fallback
    $profiles = admin_student_profiles_load_file();
    $remaining = [];
    foreach ($profiles as $p) {
        if (($p['id'] ?? '') === $id) {
            continue;
        }
        $remaining[] = $p;
    }
    admin_student_profiles_save_file($remaining);

    try {
        require_once __DIR__ . '/_bootstrap.php';
        admin_activity_log_create([
            'actorName' => $actor,
            'actorRole' => 'Quản trị viên',
            'action' => 'Xóa vĩnh viễn hồ sơ học viên',
            'targetType' => 'student',
            'targetId' => $id,
            'targetName' => $fullName,
            'details' => "Xóa vĩnh viễn hồ sơ học viên {$fullName} (Mã: {$studentCode}) và toàn bộ tài liệu đính kèm khỏi máy chủ.",
        ]);
    } catch (Throwable) {}

    return true;
}

function admin_student_profiles_empty_trash(string $actor = 'Admin'): int
{
    $trashIds = [];
    $database = admin_student_profiles_database();
    if ($database !== null) {
        try {
            $stmt = $database->query("SELECT id FROM student_profiles WHERE status = 'trash'");
            $rows = $stmt ? $stmt->fetchAll() : [];
            foreach ($rows as $r) {
                $trashIds[(string) $r['id']] = true;
            }
        } catch (Throwable) {}
    }

    $profiles = admin_student_profiles_load_file();
    foreach ($profiles as $p) {
        if (($p['status'] ?? '') === 'trash' && !empty($p['id'])) {
            $trashIds[(string) $p['id']] = true;
        }
    }

    $count = 0;
    foreach (array_keys($trashIds) as $id) {
        if (admin_student_profile_delete_permanent($id, $actor)) {
            $count++;
        }
    }
    return $count;
}
