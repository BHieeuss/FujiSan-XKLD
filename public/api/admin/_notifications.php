<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

function admin_notifications_file_path(): string
{
    return admin_storage_directory() . DIRECTORY_SEPARATOR . 'notifications.json';
}

function admin_activity_logs_file_path(): string
{
    return admin_storage_directory() . DIRECTORY_SEPARATOR . 'activity-logs.json';
}

function admin_tasks_file_path(): string
{
    return admin_storage_directory() . DIRECTORY_SEPARATOR . 'tasks.json';
}

function admin_staff_file_path(): string
{
    return admin_storage_directory() . DIRECTORY_SEPARATOR . 'staff.json';
}

function admin_generate_uuid(): string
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

// -------------------------------------------------------------
// STAFF STORE (ĐỒNG BỘ TRỰC TIẾP TỪ HỆ THỐNG NGƯỜI DÙNG / NHÂN SỰ THỰC)
// -------------------------------------------------------------
function admin_staff_resolve_id(string $id): string
{
    $trimmed = trim($id);
    if ($trimmed === '') {
        return '';
    }

    $legacyMap = [
        'staff-admin' => 'usr-super-admin',
        'staff-01' => 'usr-mai-nguyen',
        'staff-02' => 'usr-binh-tran',
        'staff-03' => 'usr-yen-le',
    ];

    return $legacyMap[$trimmed] ?? $trimmed;
}

/**
 * Truy xuất danh sách nhân viên trực tiếp từ hệ thống Quản lý Người dùng & Phân quyền.
 * Tuyệt đối không dùng danh sách gán cứng tách rời.
 */
function admin_staff_list(bool $onlyActive = false): array
{
    require_once __DIR__ . '/_rbac.php';

    $users = admin_users_list();
    $staffList = [];

    foreach ($users as $u) {
        $status = (string) ($u['status'] ?? 'active');
        $isActive = ($status === 'active');
        if ($onlyActive && !$isActive) {
            continue;
        }

        $username = (string) ($u['username'] ?? '');
        $fullName = trim((string) ($u['fullName'] ?? ''));
        $isSuper = !empty($u['isSuperAdmin']) || strtolower($username) === 'admin' || (($u['roleId'] ?? '') === 'super_admin');

        $staffList[] = [
            'id' => (string) ($u['id'] ?? $username),
            'username' => $username,
            'name' => $fullName !== '' ? $fullName : $username,
            'role' => (string) ($u['roleName'] ?? 'Nhân viên'),
            'roleId' => (string) ($u['roleId'] ?? 'viewer'),
            'department' => (string) ($u['department'] ?? ''),
            'email' => (string) ($u['email'] ?? ''),
            'phone' => (string) ($u['phone'] ?? ''),
            'avatarUrl' => (string) ($u['avatarUrl'] ?? ''),
            'status' => $status,
            'isActive' => $isActive,
            'isSuperAdmin' => $isSuper,
            'createdAt' => (string) ($u['createdAt'] ?? ''),
        ];
    }

    // Ưu tiên nhân viên đang hoạt động trước, nhân viên bị khóa xếp sau để dễ chọn
    usort($staffList, static function (array $a, array $b): int {
        if ($a['isActive'] !== $b['isActive']) {
            return $a['isActive'] ? -1 : 1;
        }
        return strnatcasecmp($a['name'], $b['name']);
    });

    return $staffList;
}

function admin_staff_find(string $id): ?array
{
    $rawId = trim($id);
    if ($rawId === '') {
        return null;
    }

    $resolvedId = admin_staff_resolve_id($rawId);
    $all = admin_staff_list(false);

    foreach ($all as $item) {
        if ($item['id'] === $resolvedId || $item['id'] === $rawId || strcasecmp($item['username'], $rawId) === 0) {
            return $item;
        }
    }

    return null;
}

// -------------------------------------------------------------
// NOTIFICATIONS RECIPIENTS & TRASH PURGE ENGINE
// -------------------------------------------------------------
function admin_notification_resolve_recipients(array $eventData): array
{
    require_once __DIR__ . '/_rbac.php';

    $users = admin_users_list();
    $recipients = [];
    $seenUserIds = [];

    $category = (string) ($eventData['category'] ?? 'system');
    $explicitUserIds = is_array($eventData['recipientUserIds'] ?? null) ? $eventData['recipientUserIds'] : [];

    foreach ($users as $u) {
        $uId = (string) ($u['id'] ?? $u['username']);
        $username = (string) ($u['username'] ?? '');
        $roleId = (string) ($u['roleId'] ?? '');
        $status = (string) ($u['status'] ?? 'active');

        // Only active users can receive notifications
        if ($status !== 'active') {
            continue;
        }

        $isSuperAdmin = ($roleId === 'super_admin' || $username === 'admin' || !empty($u['isSuperAdmin']));
        $isExplicitTarget = in_array($uId, $explicitUserIds, true) || in_array($username, $explicitUserIds, true);
        $isAdminRole = ($roleId === 'admin');

        // Rule 1: Super Admin ALWAYS receives notifications across the entire system
        // Rule 2: Explicitly specified recipient
        // Rule 3: General Admins receive orders, students, tasks, and system events
        $shouldReceive = false;
        if ($isSuperAdmin) {
            $shouldReceive = true;
        } elseif ($isExplicitTarget) {
            $shouldReceive = true;
        } elseif ($isAdminRole) {
            $shouldReceive = true;
        } else {
            // Check specific role permissions
            $permCalc = admin_user_effective_permissions($u);
            $userPerms = is_array($permCalc['effectivePermissions'] ?? null) ? $permCalc['effectivePermissions'] : [];
            if ($category === 'orders' && in_array('orders.view', $userPerms, true)) {
                $shouldReceive = true;
            } elseif ($category === 'students' && in_array('students.view', $userPerms, true)) {
                $shouldReceive = true;
            } elseif ($category === 'tasks' && (in_array('tasks.manage', $userPerms, true) || in_array('tasks.view', $userPerms, true) || in_array('tasks.update_progress', $userPerms, true))) {
                $shouldReceive = true;
            }
        }

        if ($shouldReceive && !isset($seenUserIds[$uId])) {
            $seenUserIds[$uId] = true;
            $recipients[] = [
                'userId' => $uId,
                'username' => $username,
                'fullName' => (string) ($u['fullName'] ?? $username),
                'isRead' => false,
                'readAt' => null,
                'isTrash' => false,
                'trashedAt' => null,
                'trashExpiresAt' => null,
            ];
        }
    }

    // Safety fallback: if no recipients resolved, guarantee super admin is included
    if (empty($recipients)) {
        $recipients[] = [
            'userId' => 'admin',
            'username' => 'admin',
            'fullName' => 'Super Administrator',
            'isRead' => false,
            'readAt' => null,
            'isTrash' => false,
            'trashedAt' => null,
            'trashExpiresAt' => null,
        ];
    }

    return $recipients;
}

function admin_notifications_normalize_legacy(array &$notifications): bool
{
    $modified = false;
    foreach ($notifications as &$item) {
        if (!isset($item['recipients']) || !is_array($item['recipients']) || empty($item['recipients'])) {
            $legacyIsRead = (bool) ($item['isRead'] ?? false);
            $legacyReadAt = !empty($item['readAt']) ? (string) $item['readAt'] : null;
            $recipients = admin_notification_resolve_recipients(['category' => $item['category'] ?? 'system']);
            foreach ($recipients as &$r) {
                $r['isRead'] = $legacyIsRead;
                $r['readAt'] = $legacyReadAt;
                $r['isTrash'] = false;
                $r['trashedAt'] = null;
                $r['trashExpiresAt'] = null;
            }
            unset($r);
            $item['recipients'] = $recipients;
            $modified = true;
        }
    }
    unset($item);
    return $modified;
}

function admin_notifications_purge_expired_trash(): int
{
    $notifications = admin_notifications_load();
    if (empty($notifications)) {
        return 0;
    }

    $now = time();
    $purgedRecipientsCount = 0;
    $modified = false;

    foreach ($notifications as $nIndex => &$item) {
        if (!isset($item['recipients']) || !is_array($item['recipients'])) {
            continue;
        }

        $activeRecipients = [];
        foreach ($item['recipients'] as $recipient) {
            $isTrash = (bool) ($recipient['isTrash'] ?? false);
            $trashExpiresAt = !empty($recipient['trashExpiresAt']) ? strtotime($recipient['trashExpiresAt']) : 0;

            // If in trash and expired past 30 days
            if ($isTrash && $trashExpiresAt > 0 && $trashExpiresAt <= $now) {
                $purgedRecipientsCount++;
                $modified = true;
                continue; // Pruned
            }
            $activeRecipients[] = $recipient;
        }

        $item['recipients'] = $activeRecipients;

        // If no recipients left and not a persistent system welcome message, prune item
        if (empty($activeRecipients) && ($item['eventType'] ?? '') !== 'system.welcome') {
            unset($notifications[$nIndex]);
            $modified = true;
        }
    }
    unset($item);

    if ($modified) {
        admin_notifications_save(array_values($notifications));
    }

    return $purgedRecipientsCount;
}

// -------------------------------------------------------------
// NOTIFICATIONS CRUD WITH USER-SCOPED READ & TRASH
// -------------------------------------------------------------
function admin_notifications_load(): array
{
    $path = admin_notifications_file_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $data = $raw === false ? null : json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function admin_notifications_save(array $notifications): void
{
    admin_write_json_file(admin_notifications_file_path(), array_values($notifications));
}

function admin_notification_create(array $data): array
{
    $now = date('Y-m-d H:i:s');
    $recipients = admin_notification_resolve_recipients($data);

    $item = [
        'id' => admin_generate_uuid(),
        'eventType' => (string) ($data['eventType'] ?? 'system.alert'),
        'category' => (string) ($data['category'] ?? 'system'), // 'orders'|'students'|'tasks'|'users'|'staff'|'system'|'security'
        'title' => trim((string) ($data['title'] ?? 'Thông báo hệ thống')),
        'message' => trim((string) ($data['message'] ?? '')),
        'actor' => [
            'id' => (string) ($data['actor']['id'] ?? 'system'),
            'name' => (string) ($data['actor']['name'] ?? 'Hệ thống'),
            'role' => (string) ($data['actor']['role'] ?? 'Admin'),
        ],
        'target' => [
            'type' => (string) ($data['target']['type'] ?? 'general'),
            'id' => (string) ($data['target']['id'] ?? ''),
            'code' => (string) ($data['target']['code'] ?? ''),
            'name' => (string) ($data['target']['name'] ?? ''),
            'url' => (string) ($data['target']['url'] ?? ''),
        ],
        'priority' => in_array($data['priority'] ?? '', ['high', 'medium', 'low'], true) ? $data['priority'] : 'medium',
        'createdAt' => $now,
        'metadata' => is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        'recipients' => $recipients,
    ];

    $notifications = admin_notifications_load();
    array_unshift($notifications, $item);

    // Keep max 600 recent notifications to avoid unbounded file growth
    if (count($notifications) > 600) {
        $notifications = array_slice($notifications, 0, 600);
    }

    admin_notifications_save($notifications);
    return $item;
}

function admin_notifications_list(string $currentUserId = '', array $filters = []): array
{
    // Auto-sync initial events from real records if store is empty
    admin_notifications_auto_sync_initial_events();

    // Auto purge expired trash records (> 30 days)
    admin_notifications_purge_expired_trash();

    $notifications = admin_notifications_load();
    if (admin_notifications_normalize_legacy($notifications)) {
        admin_notifications_save($notifications);
    }

    $normalizedUserId = trim($currentUserId);
    if ($normalizedUserId === '') {
        $normalizedUserId = 'admin';
    }

    $view = trim((string) ($filters['view'] ?? 'inbox')); // 'inbox' | 'trash'
    $tab = trim((string) ($filters['tab'] ?? 'all'));
    $priority = trim((string) ($filters['priority'] ?? 'all'));
    $search = mb_strtolower(trim((string) ($filters['search'] ?? '')), 'UTF-8');
    $limit = max(1, min(100, (int) ($filters['limit'] ?? 10)));
    $offset = max(0, (int) ($filters['offset'] ?? 0));

    $now = time();
    $inboxUnreadCount = 0;
    $trashCount = 0;
    $filtered = [];

    foreach ($notifications as $item) {
        $recipients = $item['recipients'] ?? [];
        $userRec = null;

        foreach ($recipients as $r) {
            $rId = (string) ($r['userId'] ?? '');
            $rUser = (string) ($r['username'] ?? '');
            if ($rId === $normalizedUserId || $rUser === $normalizedUserId) {
                $userRec = $r;
                break;
            }
        }

        // If user is super admin or admin and was not explicitly in recipients, auto-bind
        if ($userRec === null && ($normalizedUserId === 'admin' || str_contains($normalizedUserId, 'admin'))) {
            $userRec = [
                'userId' => $normalizedUserId,
                'username' => 'admin',
                'fullName' => 'Super Administrator',
                'isRead' => (bool) ($item['isRead'] ?? false),
                'readAt' => !empty($item['readAt']) ? (string) $item['readAt'] : null,
                'isTrash' => false,
                'trashedAt' => null,
                'trashExpiresAt' => null,
            ];
        }

        if ($userRec === null) {
            continue; // Not for this user
        }

        $isTrash = (bool) ($userRec['isTrash'] ?? false);
        $isRead = (bool) ($userRec['isRead'] ?? false);

        if (!$isTrash) {
            if (!$isRead) {
                $inboxUnreadCount++;
            }
        } else {
            $trashCount++;
        }

        // Filter by View
        if ($view === 'trash' && !$isTrash) {
            continue;
        }
        if ($view === 'inbox' && $isTrash) {
            continue;
        }

        // Filter by Tab
        if ($tab === 'unread' && $isRead) {
            continue;
        }
        if ($tab !== 'all' && $tab !== 'unread' && ($item['category'] ?? '') !== $tab) {
            continue;
        }

        // Filter by Priority
        if ($priority !== 'all' && ($item['priority'] ?? 'medium') !== $priority) {
            continue;
        }

        // Filter by Search
        if ($search !== '') {
            $haystack = mb_strtolower(
                ($item['title'] ?? '') . ' ' .
                ($item['message'] ?? '') . ' ' .
                ($item['actor']['name'] ?? '') . ' ' .
                ($item['target']['name'] ?? '') . ' ' .
                ($item['target']['code'] ?? ''),
                'UTF-8'
            );
            if (!str_contains($haystack, $search)) {
                continue;
            }
        }

        // Decorate with user-scoped states
        $decorated = $item;
        $decorated['isRead'] = $isRead;
        $decorated['readAt'] = $userRec['readAt'] ?? null;
        $decorated['isTrash'] = $isTrash;
        $decorated['trashedAt'] = $userRec['trashedAt'] ?? null;
        $decorated['trashExpiresAt'] = $userRec['trashExpiresAt'] ?? null;

        if ($isTrash) {
            $expTimestamp = !empty($userRec['trashExpiresAt']) ? strtotime($userRec['trashExpiresAt']) : ($now + 30 * 86400);
            $secondsRemaining = max(0, $expTimestamp - $now);
            $daysRemaining = (int) ceil($secondsRemaining / 86400);
            $decorated['daysRemaining'] = $daysRemaining;

            if ($daysRemaining <= 1) {
                $decorated['humanExpiryLabel'] = 'Sắp bị xóa vĩnh viễn (hôm nay)';
            } elseif ($daysRemaining === 2) {
                $decorated['humanExpiryLabel'] = 'Còn 1 ngày';
            } else {
                $decorated['humanExpiryLabel'] = 'Còn ' . $daysRemaining . ' ngày';
            }
        }

        $filtered[] = $decorated;
    }

    $total = count($filtered);
    $items = array_values(array_slice($filtered, $offset, $limit));

    return [
        'items' => $items,
        'total' => $total,
        'unreadCount' => $inboxUnreadCount,
        'trashCount' => $trashCount,
    ];
}

function admin_notification_mark_read(string $id, string $currentUserId = ''): bool
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $updated = false;
    $now = date('Y-m-d H:i:s');

    foreach ($notifications as &$item) {
        if ($item['id'] === $id) {
            $foundRec = false;
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                foreach ($item['recipients'] as &$r) {
                    if (($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) {
                        $foundRec = true;
                        if (!$r['isRead']) {
                            $r['isRead'] = true;
                            $r['readAt'] = $now;
                            $updated = true;
                        }
                        break;
                    }
                }
                unset($r);
            }

            if (!$foundRec && ($userId === 'admin' || str_contains($userId, 'admin'))) {
                $item['recipients'][] = [
                    'userId' => $userId,
                    'username' => 'admin',
                    'fullName' => 'Super Administrator',
                    'isRead' => true,
                    'readAt' => $now,
                    'isTrash' => false,
                    'trashedAt' => null,
                    'trashExpiresAt' => null,
                ];
                $updated = true;
            }
            break;
        }
    }
    unset($item);

    if ($updated) {
        admin_notifications_save($notifications);
    }
    return $updated;
}

function admin_notification_mark_unread(string $id, string $currentUserId = ''): bool
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $updated = false;

    foreach ($notifications as &$item) {
        if ($item['id'] === $id) {
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                foreach ($item['recipients'] as &$r) {
                    if (($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) {
                        if ($r['isRead']) {
                            $r['isRead'] = false;
                            $r['readAt'] = null;
                            $updated = true;
                        }
                        break;
                    }
                }
                unset($r);
            }
            break;
        }
    }
    unset($item);

    if ($updated) {
        admin_notifications_save($notifications);
    }
    return $updated;
}

function admin_notifications_mark_all_read(string $currentUserId = ''): int
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $count = 0;
    $now = date('Y-m-d H:i:s');

    foreach ($notifications as &$item) {
        if (isset($item['recipients']) && is_array($item['recipients'])) {
            foreach ($item['recipients'] as &$r) {
                if (($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) {
                    if (!$r['isRead'] && !($r['isTrash'] ?? false)) {
                        $r['isRead'] = true;
                        $r['readAt'] = $now;
                        $count++;
                    }
                    break;
                }
            }
            unset($r);
        }
    }
    unset($item);

    if ($count > 0) {
        admin_notifications_save($notifications);
    }
    return $count;
}

function admin_notification_move_to_trash(string $id, string $currentUserId = ''): bool
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $now = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + 30 * 86400);
    $updated = false;

    foreach ($notifications as &$item) {
        if ($item['id'] === $id) {
            $foundRec = false;
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                foreach ($item['recipients'] as &$r) {
                    if (($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) {
                        $foundRec = true;
                        if (!($r['isTrash'] ?? false)) {
                            $r['isTrash'] = true;
                            $r['trashedAt'] = $now;
                            $r['trashExpiresAt'] = $expiresAt;
                            $updated = true;
                        }
                        break;
                    }
                }
                unset($r);
            }

            if (!$foundRec && ($userId === 'admin' || str_contains($userId, 'admin'))) {
                $item['recipients'][] = [
                    'userId' => $userId,
                    'username' => 'admin',
                    'fullName' => 'Super Administrator',
                    'isRead' => (bool) ($item['isRead'] ?? false),
                    'readAt' => !empty($item['readAt']) ? (string) $item['readAt'] : null,
                    'isTrash' => true,
                    'trashedAt' => $now,
                    'trashExpiresAt' => $expiresAt,
                ];
                $updated = true;
            }
            break;
        }
    }
    unset($item);

    if ($updated) {
        admin_notifications_save($notifications);
    }
    return $updated;
}

function admin_notifications_bulk_trash(array $ids, string $currentUserId = ''): int
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $now = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + 30 * 86400);
    $count = 0;
    $idMap = array_flip($ids);

    foreach ($notifications as &$item) {
        if (isset($idMap[$item['id']])) {
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                foreach ($item['recipients'] as &$r) {
                    if (($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) {
                        if (!($r['isTrash'] ?? false)) {
                            $r['isTrash'] = true;
                            $r['trashedAt'] = $now;
                            $r['trashExpiresAt'] = $expiresAt;
                            $count++;
                        }
                        break;
                    }
                }
                unset($r);
            }
        }
    }
    unset($item);

    if ($count > 0) {
        admin_notifications_save($notifications);
    }
    return $count;
}

function admin_notification_restore_from_trash(string $id, string $currentUserId = ''): bool
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $updated = false;

    foreach ($notifications as &$item) {
        if ($item['id'] === $id) {
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                foreach ($item['recipients'] as &$r) {
                    if (($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) {
                        if ($r['isTrash'] ?? false) {
                            $r['isTrash'] = false;
                            $r['trashedAt'] = null;
                            $r['trashExpiresAt'] = null;
                            $updated = true;
                        }
                        break;
                    }
                }
                unset($r);
            }
            break;
        }
    }
    unset($item);

    if ($updated) {
        admin_notifications_save($notifications);
    }
    return $updated;
}

function admin_notifications_bulk_restore(array $ids, string $currentUserId = ''): int
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $count = 0;
    $idMap = array_flip($ids);

    foreach ($notifications as &$item) {
        if (isset($idMap[$item['id']])) {
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                foreach ($item['recipients'] as &$r) {
                    if (($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) {
                        if ($r['isTrash'] ?? false) {
                            $r['isTrash'] = false;
                            $r['trashedAt'] = null;
                            $r['trashExpiresAt'] = null;
                            $count++;
                        }
                        break;
                    }
                }
                unset($r);
            }
        }
    }
    unset($item);

    if ($count > 0) {
        admin_notifications_save($notifications);
    }
    return $count;
}

function admin_notification_permanent_delete(string $id, string $currentUserId = ''): bool
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $modified = false;

    foreach ($notifications as $nIndex => &$item) {
        if ($item['id'] === $id) {
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                $remains = [];
                foreach ($item['recipients'] as $r) {
                    if (($r['userId'] ?? '') !== $userId && ($r['username'] ?? '') !== $userId) {
                        $remains[] = $r;
                    } else {
                        $modified = true;
                    }
                }
                $item['recipients'] = $remains;

                // If no recipients left anywhere, delete root item
                if (empty($remains) && ($item['eventType'] ?? '') !== 'system.welcome') {
                    unset($notifications[$nIndex]);
                }
            }
            break;
        }
    }
    unset($item);

    if ($modified) {
        admin_notifications_save(array_values($notifications));
    }
    return $modified;
}

function admin_notifications_bulk_permanent_delete(array $ids, string $currentUserId = ''): int
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $count = 0;
    $idMap = array_flip($ids);

    foreach ($notifications as $nIndex => &$item) {
        if (isset($idMap[$item['id']])) {
            if (isset($item['recipients']) && is_array($item['recipients'])) {
                $remains = [];
                $foundUser = false;
                foreach ($item['recipients'] as $r) {
                    if (($r['userId'] ?? '') !== $userId && ($r['username'] ?? '') !== $userId) {
                        $remains[] = $r;
                    } else {
                        $foundUser = true;
                    }
                }
                if ($foundUser) {
                    $count++;
                    $item['recipients'] = $remains;
                    if (empty($remains) && ($item['eventType'] ?? '') !== 'system.welcome') {
                        unset($notifications[$nIndex]);
                    }
                }
            }
        }
    }
    unset($item);

    if ($count > 0) {
        admin_notifications_save(array_values($notifications));
    }
    return $count;
}

function admin_notifications_empty_trash(string $currentUserId = ''): int
{
    $notifications = admin_notifications_load();
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $count = 0;

    foreach ($notifications as $nIndex => &$item) {
        if (isset($item['recipients']) && is_array($item['recipients'])) {
            $remains = [];
            $foundTrash = false;
            foreach ($item['recipients'] as $r) {
                if ((($r['userId'] ?? '') === $userId || ($r['username'] ?? '') === $userId) && ($r['isTrash'] ?? false)) {
                    $foundTrash = true;
                    $count++;
                } else {
                    $remains[] = $r;
                }
            }
            if ($foundTrash) {
                $item['recipients'] = $remains;
                if (empty($remains) && ($item['eventType'] ?? '') !== 'system.welcome') {
                    unset($notifications[$nIndex]);
                }
            }
        }
    }
    unset($item);

    if ($count > 0) {
        admin_notifications_save(array_values($notifications));
    }
    return $count;
}

function admin_notifications_unread_count(string $currentUserId = ''): int
{
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $res = admin_notifications_list($userId, ['limit' => 1]);
    return (int) ($res['unreadCount'] ?? 0);
}

function admin_notifications_trash_count(string $currentUserId = ''): int
{
    $userId = trim($currentUserId) !== '' ? trim($currentUserId) : 'admin';
    $res = admin_notifications_list($userId, ['view' => 'trash', 'limit' => 1]);
    return (int) ($res['trashCount'] ?? 0);
}

// -------------------------------------------------------------
// ACTIVITY LOGS (AUDIT BEFORE / AFTER)
// -------------------------------------------------------------
function admin_activity_logs_load(): array
{
    $path = admin_activity_logs_file_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $data = $raw === false ? null : json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function admin_activity_logs_save(array $logs): void
{
    admin_write_json_file(admin_activity_logs_file_path(), array_values($logs));
}

function admin_activity_log_create(array $data): array
{
    $now = date('Y-m-d H:i:s');
    $log = [
        'id' => admin_generate_uuid(),
        'actorName' => trim((string) ($data['actorName'] ?? 'Admin')),
        'actorRole' => trim((string) ($data['actorRole'] ?? 'Quản trị viên')),
        'action' => trim((string) ($data['action'] ?? 'Cập nhật hệ thống')),
        'targetType' => trim((string) ($data['targetType'] ?? 'general')), // 'order'|'student'|'task'|'system'
        'targetId' => trim((string) ($data['targetId'] ?? '')),
        'targetName' => trim((string) ($data['targetName'] ?? '')),
        'details' => is_array($data['details'] ?? null) ? json_encode($data['details'], JSON_UNESCAPED_UNICODE) : trim((string) ($data['details'] ?? '')),
        'changes' => is_array($data['changes'] ?? null) ? $data['changes'] : [],
        'createdAt' => $now,
    ];

    $logs = admin_activity_logs_load();
    array_unshift($logs, $log);

    if (count($logs) > 600) {
        $logs = array_slice($logs, 0, 600);
    }

    admin_activity_logs_save($logs);
    return $log;
}

function admin_activity_logs_list(array $filters = []): array
{
    $logs = admin_activity_logs_load();
    $targetType = trim((string) ($filters['targetType'] ?? 'all'));
    $search = mb_strtolower(trim((string) ($filters['search'] ?? '')), 'UTF-8');
    $limit = max(1, min(100, (int) ($filters['limit'] ?? 20)));

    $filtered = array_filter($logs, static function (array $item) use ($targetType, $search): bool {
        if ($targetType !== 'all' && ($item['targetType'] ?? '') !== $targetType) {
            return false;
        }
        if ($search !== '') {
            $haystack = mb_strtolower(
                ($item['action'] ?? '') . ' ' .
                ($item['actorName'] ?? '') . ' ' .
                ($item['targetName'] ?? '') . ' ' .
                ($item['details'] ?? ''),
                'UTF-8'
            );
            if (!str_contains($haystack, $search)) {
                return false;
            }
        }
        return true;
    });

    return array_values(array_slice($filtered, 0, $limit));
}

// -------------------------------------------------------------
// TASKS & WORK ASSIGNMENT ENGINE (PHÂN CÔNG, TIẾN ĐỘ & LỊCH)
// -------------------------------------------------------------
function admin_task_normalize_status(string $status): string
{
    return match (trim($status)) {
        'hoan_thanh' => 'hoan_thanh',
        'dang_thuc_hien', 'dang_xu_ly', 'cho_bo_sung', 'can_xac_nhan' => 'dang_thuc_hien',
        default => 'chua_thuc_hien',
    };
}

function admin_task_normalize_date(?string $dateValue): ?string
{
    $raw = trim((string) ($dateValue ?? ''));
    if ($raw === '') {
        return null;
    }

    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
        $ts = strtotime($m[1]);
        return $ts !== false ? date('Y-m-d', $ts) : null;
    }

    $ts = strtotime($raw);
    return $ts !== false ? date('Y-m-d', $ts) : null;
}

function admin_task_sync_status_and_progress(string $rawStatus, mixed $rawProgress, ?string $prevCompletedAt, string $now): array
{
    $status = admin_task_normalize_status($rawStatus);
    $hasExplicitProgress = $rawProgress !== null && $rawProgress !== '' && is_numeric($rawProgress);
    $progress = $hasExplicitProgress ? max(0, min(100, (int) $rawProgress)) : null;

    if ($status === 'hoan_thanh') {
        if ($progress !== null && $progress < 100 && $hasExplicitProgress && $rawProgress !== 100) {
            // Nếu chỉ truyền progress < 100 thì ưu tiên progress trong update-progress riêng
            $progress = 100;
        }
        return [
            'status' => 'hoan_thanh',
            'progressPercent' => 100,
            'completedAt' => $prevCompletedAt ?: $now,
        ];
    }

    if ($progress !== null) {
        if ($progress >= 100) {
            return [
                'status' => 'hoan_thanh',
                'progressPercent' => 100,
                'completedAt' => $prevCompletedAt ?: $now,
            ];
        }
        if ($progress > 0) {
            return [
                'status' => 'dang_thuc_hien',
                'progressPercent' => $progress,
                'completedAt' => null,
            ];
        }
        return [
            'status' => 'chua_thuc_hien',
            'progressPercent' => 0,
            'completedAt' => null,
        ];
    }

    if ($status === 'dang_thuc_hien') {
        return [
            'status' => 'dang_thuc_hien',
            'progressPercent' => 50,
            'completedAt' => null,
        ];
    }

    return [
        'status' => 'chua_thuc_hien',
        'progressPercent' => 0,
        'completedAt' => null,
    ];
}

function admin_task_resolve_assignees(array $data, array $staffList, ?array $existingTask = null): array
{
    $staffById = [];
    $staffByUsername = [];
    foreach ($staffList as $s) {
        $staffById[$s['id']] = $s;
        if (!empty($s['username'])) {
            $staffByUsername[strtolower($s['username'])] = $s;
        }
    }

    $rawIds = [];
    if (isset($data['assignedUserIds']) && is_array($data['assignedUserIds'])) {
        $rawIds = $data['assignedUserIds'];
    } elseif (isset($data['assignedTo']) && trim((string) $data['assignedTo']) !== '') {
        $rawIds = [trim((string) $data['assignedTo'])];
    } elseif ($existingTask !== null) {
        if (isset($existingTask['assignedUserIds']) && is_array($existingTask['assignedUserIds']) && !empty($existingTask['assignedUserIds'])) {
            $rawIds = $existingTask['assignedUserIds'];
        } elseif (!empty($existingTask['assignedTo'])) {
            $rawIds = [(string) $existingTask['assignedTo']];
        }
    }

    // Lưu tên dự phòng theo ID từ bản ghi cũ hoặc payload nếu nhân viên không còn trong hệ thống
    $fallbackNames = [];
    if ($existingTask !== null) {
        if (!empty($existingTask['assignedTo'])) {
            $fallbackNames[(string) $existingTask['assignedTo']] = (string) ($existingTask['assignedToName'] ?? '');
            $fallbackNames[admin_staff_resolve_id((string) $existingTask['assignedTo'])] = (string) ($existingTask['assignedToName'] ?? '');
        }
        foreach ((array) ($existingTask['assignees'] ?? []) as $oldA) {
            if (!empty($oldA['id']) && !empty($oldA['name'])) {
                $fallbackNames[(string) $oldA['id']] = (string) $oldA['name'];
                $fallbackNames[admin_staff_resolve_id((string) $oldA['id'])] = (string) $oldA['name'];
            }
        }
    }
    if (!empty($data['assignedToName']) && !empty($data['assignedTo'])) {
        $fallbackNames[(string) $data['assignedTo']] = (string) $data['assignedToName'];
    }

    $assignees = [];
    $seen = [];
    foreach ($rawIds as $candidateId) {
        $raw = trim((string) $candidateId);
        if ($raw === '') {
            continue;
        }
        $resolved = admin_staff_resolve_id($raw);
        $staff = $staffById[$resolved] ?? $staffById[$raw] ?? $staffByUsername[strtolower($raw)] ?? null;
        $finalId = $staff ? $staff['id'] : $resolved;

        if (isset($seen[$finalId])) {
            continue;
        }
        $seen[$finalId] = true;

        if ($staff !== null) {
            $assignees[] = [
                'id' => $staff['id'],
                'username' => $staff['username'],
                'name' => $staff['name'],
                'role' => $staff['role'],
                'department' => $staff['department'],
                'avatarUrl' => $staff['avatarUrl'] ?? '',
                'isActive' => (bool) ($staff['isActive'] ?? true),
                'isMissing' => false,
            ];
        } else {
            $preservedName = trim((string) ($fallbackNames[$finalId] ?? $fallbackNames[$raw] ?? 'Nhân viên cũ'));
            $assignees[] = [
                'id' => $finalId,
                'username' => '',
                'name' => $preservedName,
                'role' => 'Tài khoản không còn tồn tại',
                'department' => '',
                'avatarUrl' => '',
                'isActive' => false,
                'isMissing' => true,
            ];
        }
    }

    $assignedUserIds = array_values(array_map(static fn (array $a): string => (string) $a['id'], $assignees));
    $assignedTo = $assignedUserIds[0] ?? '';
    $assignedToName = implode(', ', array_map(static fn (array $a): string => (string) $a['name'], $assignees));

    return [
        'assignees' => $assignees,
        'assignedUserIds' => $assignedUserIds,
        'assignedTo' => $assignedTo,
        'assignedToName' => $assignedToName !== '' ? $assignedToName : 'Chưa phân công',
    ];
}

function admin_task_hydrate_row(array $rawTask, array $staffList): array
{
    $today = date('Y-m-d');
    $now = date('Y-m-d H:i:s');
    $createdAt = !empty($rawTask['createdAt']) ? (string) $rawTask['createdAt'] : $now;
    $updatedAt = !empty($rawTask['updatedAt']) ? (string) $rawTask['updatedAt'] : $createdAt;

    $rawStatus = (string) ($rawTask['status'] ?? 'chua_thuc_hien');
    $synced = admin_task_sync_status_and_progress(
        $rawStatus,
        $rawTask['progressPercent'] ?? null,
        !empty($rawTask['completedAt']) ? (string) $rawTask['completedAt'] : null,
        $updatedAt
    );

    $startDate = admin_task_normalize_date($rawTask['startDate'] ?? null);
    if ($startDate === null) {
        $startDate = admin_task_normalize_date($createdAt) ?? $today;
    }

    $hasEndDateKey = array_key_exists('endDate', $rawTask);
    $endDate = admin_task_normalize_date($rawTask['endDate'] ?? null);
    if (!$hasEndDateKey && $endDate === null && !empty($rawTask['dueAt'])) {
        $dueOnly = admin_task_normalize_date((string) $rawTask['dueAt']);
        if ($dueOnly !== null) {
            $endDate = $dueOnly;
            if ($endDate < $startDate) {
                $startDate = $endDate;
            }
        }
    }
    if ($endDate !== null && $endDate < $startDate) {
        $endDate = $startDate;
    }

    $deadlineDate = $endDate ?? $startDate;
    $dueAt = !empty($rawTask['dueAt']) ? (string) $rawTask['dueAt'] : ($deadlineDate . ' 23:59:59');
    $isOverdue = ($synced['status'] !== 'hoan_thanh') && ($deadlineDate < $today);

    $seedAssignees = is_array($rawTask['assignees'] ?? null) ? $rawTask['assignees'] : [];
    $rawIdsForResolve = !empty($rawTask['assignedUserIds']) && is_array($rawTask['assignedUserIds'])
        ? $rawTask['assignedUserIds']
        : (!empty($seedAssignees)
            ? array_map(static fn ($a) => (string) ($a['id'] ?? ''), $seedAssignees)
            : (!empty($rawTask['assignedTo']) ? [(string) $rawTask['assignedTo']] : []));

    $resolvedAssignees = admin_task_resolve_assignees(
        ['assignedUserIds' => $rawIdsForResolve],
        $staffList,
        $rawTask
    );

    return [
        'id' => (string) ($rawTask['id'] ?? admin_generate_uuid()),
        'title' => trim((string) ($rawTask['title'] ?? 'Công việc cần xử lý')),
        'description' => trim((string) ($rawTask['description'] ?? '')),
        'category' => (string) ($rawTask['category'] ?? 'general'),
        'priority' => in_array($rawTask['priority'] ?? '', ['high', 'medium', 'low'], true) ? $rawTask['priority'] : 'medium',
        'status' => $synced['status'],
        'progressPercent' => $synced['progressPercent'],
        'startDate' => $startDate,
        'endDate' => $endDate,
        'dueAt' => $dueAt,
        'isOverdue' => $isOverdue,
        'targetType' => (string) ($rawTask['targetType'] ?? 'general'),
        'targetId' => (string) ($rawTask['targetId'] ?? ''),
        'targetName' => (string) ($rawTask['targetName'] ?? ''),
        'targetUrl' => (string) ($rawTask['targetUrl'] ?? ''),
        'assignedTo' => $resolvedAssignees['assignedTo'],
        'assignedToName' => $resolvedAssignees['assignedToName'],
        'assignedUserIds' => $resolvedAssignees['assignedUserIds'],
        'assignees' => $resolvedAssignees['assignees'],
        'assignedById' => (string) ($rawTask['assignedById'] ?? ''),
        'assignedBy' => (string) ($rawTask['assignedBy'] ?? 'Quản trị viên'),
        'completedAt' => $synced['completedAt'],
        'notes' => trim((string) ($rawTask['notes'] ?? '')),
        'createdAt' => $createdAt,
        'updatedAt' => $updatedAt,
    ];
}

function admin_tasks_database(): ?PDO
{
    $database = admin_database();
    if ($database === null) {
        return null;
    }

    try {
        $count = (int) $database->query('SELECT COUNT(*) FROM admin_tasks')->fetchColumn();
        if ($count === 0) {
            $path = admin_tasks_file_path();
            if (is_file($path)) {
                $raw = file_get_contents($path);
                $fileTasks = $raw === false ? null : json_decode($raw, true);
                if (is_array($fileTasks) && !empty($fileTasks)) {
                    $staffList = admin_staff_list(false);
                    foreach ($fileTasks as $ft) {
                        if (is_array($ft) && !empty($ft['id'])) {
                            $hydrated = admin_task_hydrate_row($ft, $staffList);
                            admin_task_upsert_database($database, $hydrated);
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[VieJap tasks database init] ' . $e->getMessage());
        return null;
    }

    return $database;
}

function admin_task_upsert_database(PDO $database, array $task): void
{
    $sql = 'INSERT INTO admin_tasks (
                id, title, description, category, priority, status, progress_percent,
                start_date, end_date, due_at, assigned_to, assigned_to_name, assignees_json,
                assigned_by_id, assigned_by, target_type, target_id, target_name, target_url,
                notes, completed_at, created_at, updated_at
            ) VALUES (
                :id, :title, :description, :category, :priority, :status, :progress_percent,
                :start_date, :end_date, :due_at, :assigned_to, :assigned_to_name, :assignees_json,
                :assigned_by_id, :assigned_by, :target_type, :target_id, :target_name, :target_url,
                :notes, :completed_at, :created_at, :updated_at
            ) ON DUPLICATE KEY UPDATE
                title = VALUES(title),
                description = VALUES(description),
                category = VALUES(category),
                priority = VALUES(priority),
                status = VALUES(status),
                progress_percent = VALUES(progress_percent),
                start_date = VALUES(start_date),
                end_date = VALUES(end_date),
                due_at = VALUES(due_at),
                assigned_to = VALUES(assigned_to),
                assigned_to_name = VALUES(assigned_to_name),
                assignees_json = VALUES(assignees_json),
                assigned_by_id = VALUES(assigned_by_id),
                assigned_by = VALUES(assigned_by),
                target_type = VALUES(target_type),
                target_id = VALUES(target_id),
                target_name = VALUES(target_name),
                target_url = VALUES(target_url),
                notes = VALUES(notes),
                completed_at = VALUES(completed_at),
                updated_at = VALUES(updated_at)';

    $stmt = $database->prepare($sql);
    $stmt->execute([
        'id' => $task['id'],
        'title' => mb_substr($task['title'], 0, 255),
        'description' => $task['description'],
        'category' => mb_substr($task['category'], 0, 48),
        'priority' => mb_substr($task['priority'], 0, 16),
        'status' => mb_substr($task['status'], 0, 32),
        'progress_percent' => (int) ($task['progressPercent'] ?? 0),
        'start_date' => $task['startDate'] ?? null,
        'end_date' => $task['endDate'] ?? null,
        'due_at' => $task['dueAt'] ?? null,
        'assigned_to' => mb_substr((string) ($task['assignedTo'] ?? ''), 0, 64),
        'assigned_to_name' => mb_substr((string) ($task['assignedToName'] ?? ''), 0, 160),
        'assignees_json' => json_encode($task['assignees'] ?? [], JSON_UNESCAPED_UNICODE),
        'assigned_by_id' => mb_substr((string) ($task['assignedById'] ?? ''), 0, 64),
        'assigned_by' => mb_substr((string) ($task['assignedBy'] ?? 'Quản trị viên'), 0, 120),
        'target_type' => mb_substr((string) ($task['targetType'] ?? 'general'), 0, 32),
        'target_id' => mb_substr((string) ($task['targetId'] ?? ''), 0, 64),
        'target_name' => mb_substr((string) ($task['targetName'] ?? ''), 0, 160),
        'target_url' => mb_substr((string) ($task['targetUrl'] ?? ''), 0, 255),
        'notes' => $task['notes'] ?? null,
        'completed_at' => $task['completedAt'] ?? null,
        'created_at' => $task['createdAt'],
        'updated_at' => $task['updatedAt'],
    ]);
}

function admin_task_from_database_row(array $row): array
{
    $assignees = [];
    if (!empty($row['assignees_json'])) {
        $decoded = json_decode((string) $row['assignees_json'], true);
        if (is_array($decoded)) {
            $assignees = $decoded;
        }
    }

    return [
        'id' => (string) $row['id'],
        'title' => (string) ($row['title'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'category' => (string) ($row['category'] ?? 'general'),
        'priority' => (string) ($row['priority'] ?? 'medium'),
        'status' => (string) ($row['status'] ?? 'chua_thuc_hien'),
        'progressPercent' => isset($row['progress_percent']) ? (int) $row['progress_percent'] : 0,
        'startDate' => !empty($row['start_date']) ? (string) $row['start_date'] : null,
        'endDate' => !empty($row['end_date']) ? (string) $row['end_date'] : null,
        'dueAt' => !empty($row['due_at']) ? (string) $row['due_at'] : '',
        'assignedTo' => (string) ($row['assigned_to'] ?? ''),
        'assignedToName' => (string) ($row['assigned_to_name'] ?? ''),
        'assignees' => $assignees,
        'assignedById' => (string) ($row['assigned_by_id'] ?? ''),
        'assignedBy' => (string) ($row['assigned_by'] ?? 'Quản trị viên'),
        'targetType' => (string) ($row['target_type'] ?? 'general'),
        'targetId' => (string) ($row['target_id'] ?? ''),
        'targetName' => (string) ($row['target_name'] ?? ''),
        'targetUrl' => (string) ($row['target_url'] ?? ''),
        'notes' => (string) ($row['notes'] ?? ''),
        'completedAt' => !empty($row['completed_at']) ? (string) $row['completed_at'] : null,
        'createdAt' => (string) ($row['created_at'] ?? date('Y-m-d H:i:s')),
        'updatedAt' => (string) ($row['updated_at'] ?? date('Y-m-d H:i:s')),
    ];
}

function admin_tasks_load(): array
{
    $staffList = admin_staff_list(false);
    $database = admin_tasks_database();

    if ($database !== null) {
        try {
            $rows = $database->query('SELECT * FROM admin_tasks ORDER BY updated_at DESC')->fetchAll();
            return array_map(
                static fn (array $r): array => admin_task_hydrate_row(admin_task_from_database_row($r), $staffList),
                $rows
            );
        } catch (Throwable $e) {
            error_log('[VieJap tasks db load] ' . $e->getMessage());
        }
    }

    $path = admin_tasks_file_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) {
        return [];
    }

    return array_map(
        static fn (array $t): array => admin_task_hydrate_row($t, $staffList),
        array_values(array_filter($data, 'is_array'))
    );
}

function admin_tasks_save(array $tasks): void
{
    admin_write_json_file(admin_tasks_file_path(), array_values($tasks));
}

function admin_task_find(string $id): ?array
{
    $targetId = trim($id);
    if ($targetId === '') {
        return null;
    }
    foreach (admin_tasks_load() as $task) {
        if ($task['id'] === $targetId) {
            return $task;
        }
    }
    return null;
}

function admin_task_create(array $data, ?array $actorUser = null): array
{
    $now = date('Y-m-d H:i:s');
    $today = date('Y-m-d');
    $staffList = admin_staff_list(false);

    $title = trim((string) ($data['title'] ?? ''));
    if ($title === '') {
        throw new InvalidArgumentException('Nội dung / tiêu đề công việc không được để trống.');
    }

    $startDate = admin_task_normalize_date($data['startDate'] ?? null) ?? $today;
    $endDateRaw = trim((string) ($data['endDate'] ?? ''));
    $endDate = $endDateRaw !== '' ? admin_task_normalize_date($endDateRaw) : null;
    if ($endDate !== null && $endDate < $startDate) {
        throw new InvalidArgumentException('Ngày kết thúc không được nhỏ hơn ngày bắt đầu.');
    }

    if ($endDate === null && !empty($data['dueAt'])) {
        $dueDate = admin_task_normalize_date((string) $data['dueAt']);
        if ($dueDate !== null && $dueDate >= $startDate) {
            $endDate = $dueDate;
        }
    }

    $deadlineDate = $endDate ?? $startDate;
    $dueAt = !empty($data['dueAt']) ? (string) $data['dueAt'] : ($deadlineDate . ' 23:59:59');

    $resolvedAssignees = admin_task_resolve_assignees($data, $staffList);
    if (empty($resolvedAssignees['assignedUserIds'])) {
        // Fallback an toàn cho hệ thống tự động tạo việc hồ sơ học viên
        $activeFirst = null;
        foreach ($staffList as $s) {
            if (!empty($s['isActive']) && empty($s['isSuperAdmin'])) {
                $activeFirst = $s;
                break;
            }
        }
        if ($activeFirst === null && !empty($staffList)) {
            $activeFirst = $staffList[0];
        }
        if ($activeFirst === null) {
            throw new InvalidArgumentException('Vui lòng chọn ít nhất 1 nhân viên thực hiện.');
        }
        $resolvedAssignees = admin_task_resolve_assignees(['assignedUserIds' => [$activeFirst['id']]], $staffList);
    }

    $statusInput = (string) ($data['status'] ?? 'chua_thuc_hien');
    $synced = admin_task_sync_status_and_progress($statusInput, $data['progressPercent'] ?? null, null, $now);

    $actorId = $actorUser ? (string) ($actorUser['id'] ?? $actorUser['username'] ?? '') : '';
    $actorName = $actorUser
        ? (string) (($actorUser['fullName'] ?? '') !== '' ? $actorUser['fullName'] : ($actorUser['username'] ?? 'Quản trị viên'))
        : (string) ($data['assignedBy'] ?? 'Quản trị viên');

    $task = admin_task_hydrate_row([
        'id' => admin_generate_uuid(),
        'title' => $title,
        'description' => trim((string) ($data['description'] ?? '')),
        'category' => (string) ($data['category'] ?? 'general'),
        'priority' => in_array($data['priority'] ?? '', ['high', 'medium', 'low'], true) ? $data['priority'] : 'medium',
        'status' => $synced['status'],
        'progressPercent' => $synced['progressPercent'],
        'startDate' => $startDate,
        'endDate' => $endDate,
        'dueAt' => $dueAt,
        'targetType' => (string) ($data['targetType'] ?? 'general'),
        'targetId' => (string) ($data['targetId'] ?? ''),
        'targetName' => (string) ($data['targetName'] ?? ''),
        'targetUrl' => (string) ($data['targetUrl'] ?? ''),
        'assignedTo' => $resolvedAssignees['assignedTo'],
        'assignedToName' => $resolvedAssignees['assignedToName'],
        'assignedUserIds' => $resolvedAssignees['assignedUserIds'],
        'assignees' => $resolvedAssignees['assignees'],
        'assignedById' => $actorId,
        'assignedBy' => $actorName,
        'completedAt' => $synced['completedAt'],
        'notes' => trim((string) ($data['notes'] ?? '')),
        'createdAt' => $now,
        'updatedAt' => $now,
    ], $staffList);

    $database = admin_tasks_database();
    if ($database !== null) {
        try {
            admin_task_upsert_database($database, $task);
        } catch (Throwable $e) {
            error_log('[VieJap task create db] ' . $e->getMessage());
        }
    }

    // Đồng bộ lưu file JSON dự phòng
    $fileTasks = [];
    $path = admin_tasks_file_path();
    if (is_file($path)) {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (is_array($decoded)) {
            $fileTasks = $decoded;
        }
    }
    array_unshift($fileTasks, $task);
    admin_tasks_save($fileTasks);

    $dateLabel = $endDate && $endDate !== $startDate
        ? date('d/m/Y', strtotime($startDate)) . ' – ' . date('d/m/Y', strtotime($endDate))
        : date('d/m/Y', strtotime($startDate));

    admin_notification_create([
        'eventType' => 'task.assigned',
        'category' => 'tasks',
        'title' => 'Công việc mới: ' . $task['title'],
        'message' => 'Giao cho: ' . $task['assignedToName'] . ' (' . $dateLabel . ')',
        'actor' => ['id' => $actorId ?: 'admin', 'name' => $actorName, 'role' => 'Quản trị viên'],
        'target' => [
            'type' => 'task',
            'id' => $task['id'],
            'name' => $task['title'],
            'url' => '/quan-tri-viejap?section=operations',
        ],
        'priority' => $task['priority'],
        'recipientUserIds' => $task['assignedUserIds'],
    ]);

    admin_activity_log_create([
        'actorName' => $actorName,
        'actorRole' => (string) ($actorUser['roleName'] ?? 'Quản trị viên'),
        'action' => 'Phân công công việc: ' . $task['title'],
        'targetType' => 'task',
        'targetId' => $task['id'],
        'targetName' => $task['title'],
        'details' => 'Giao cho: ' . $task['assignedToName'] . ' | Thời gian: ' . $dateLabel,
    ]);

    return $task;
}

function admin_task_update(string $id, array $updates, ?array $actorUser = null): ?array
{
    $tasks = admin_tasks_load();
    $foundIndex = -1;
    foreach ($tasks as $idx => $t) {
        if ($t['id'] === $id) {
            $foundIndex = $idx;
            break;
        }
    }
    if ($foundIndex === -1) {
        return null;
    }

    $existing = $tasks[$foundIndex];
    $now = date('Y-m-d H:i:s');
    $staffList = admin_staff_list(false);
    $prevStatus = $existing['status'];
    $prevAssigneesName = $existing['assignedToName'];

    $title = array_key_exists('title', $updates) ? trim((string) $updates['title']) : $existing['title'];
    if ($title === '') {
        throw new InvalidArgumentException('Nội dung công việc không được để trống.');
    }

    $description = array_key_exists('description', $updates)
        ? trim((string) $updates['description'])
        : $existing['description'];

    $startDate = array_key_exists('startDate', $updates)
        ? (admin_task_normalize_date((string) $updates['startDate']) ?? $existing['startDate'])
        : $existing['startDate'];

    $endDate = $existing['endDate'];
    if (array_key_exists('endDate', $updates)) {
        $endDateStr = trim((string) ($updates['endDate'] ?? ''));
        $endDate = $endDateStr !== '' ? admin_task_normalize_date($endDateStr) : null;
    } elseif (!empty($updates['dueAt'])) {
        $dueDateOnly = admin_task_normalize_date((string) $updates['dueAt']);
        if ($dueDateOnly !== null) {
            $endDate = $dueDateOnly;
        }
    }

    if ($endDate !== null && $endDate < $startDate) {
        throw new InvalidArgumentException('Ngày kết thúc không được nhỏ hơn ngày bắt đầu.');
    }

    $deadlineDate = $endDate ?? $startDate;
    $dueAt = !empty($updates['dueAt']) ? (string) $updates['dueAt'] : ($deadlineDate . ' 23:59:59');

    // Cập nhật nhân viên nếu có trường assignedUserIds hoặc assignedTo
    $assigneeUpdatePayload = [];
    if (array_key_exists('assignedUserIds', $updates)) {
        $assigneeUpdatePayload['assignedUserIds'] = is_array($updates['assignedUserIds']) ? $updates['assignedUserIds'] : [];
    } elseif (array_key_exists('assignedTo', $updates)) {
        $assigneeUpdatePayload['assignedTo'] = (string) $updates['assignedTo'];
    }

    $resolvedAssignees = !empty($assigneeUpdatePayload)
        ? admin_task_resolve_assignees($assigneeUpdatePayload, $staffList, $existing)
        : [
            'assignees' => $existing['assignees'],
            'assignedUserIds' => $existing['assignedUserIds'],
            'assignedTo' => $existing['assignedTo'],
            'assignedToName' => $existing['assignedToName'],
        ];

    if (empty($resolvedAssignees['assignedUserIds'])) {
        throw new InvalidArgumentException('Vui lòng chọn ít nhất 1 nhân viên thực hiện.');
    }

    $hasStatusKey = array_key_exists('status', $updates);
    $hasProgressKey = array_key_exists('progressPercent', $updates) && $updates['progressPercent'] !== null && $updates['progressPercent'] !== '';

    $nextStatus = $hasStatusKey ? admin_task_normalize_status((string) $updates['status']) : $existing['status'];
    $nextProgress = $hasProgressKey ? max(0, min(100, (int) $updates['progressPercent'])) : $existing['progressPercent'];

    if ($hasProgressKey && !$hasStatusKey) {
        // Suy trạng thái từ % mới nhập trực tiếp trên bảng
        if ($nextProgress >= 100) {
            $nextStatus = 'hoan_thanh';
        } elseif ($nextProgress > 0) {
            $nextStatus = 'dang_thuc_hien';
        } else {
            $nextStatus = 'chua_thuc_hien';
        }
    } elseif ($hasStatusKey && !$hasProgressKey) {
        if ($nextStatus === 'hoan_thanh') {
            $nextProgress = 100;
        } elseif ($nextStatus === 'chua_thuc_hien') {
            $nextProgress = 0;
        } elseif ($nextProgress <= 0 || $nextProgress >= 100) {
            $nextProgress = 50;
        }
    }

    $completedAt = $existing['completedAt'];
    if ($nextStatus === 'hoan_thanh') {
        $nextProgress = 100;
        if ($prevStatus !== 'hoan_thanh' || empty($completedAt)) {
            $completedAt = $now;
        }
    } else {
        $completedAt = null;
    }

    $updatedTask = admin_task_hydrate_row([
        ...$existing,
        'title' => $title,
        'description' => $description,
        'priority' => (isset($updates['priority']) && in_array($updates['priority'], ['high', 'medium', 'low'], true))
            ? $updates['priority']
            : $existing['priority'],
        'status' => $nextStatus,
        'progressPercent' => $nextProgress,
        'startDate' => $startDate,
        'endDate' => $endDate,
        'dueAt' => $dueAt,
        'assignedTo' => $resolvedAssignees['assignedTo'],
        'assignedToName' => $resolvedAssignees['assignedToName'],
        'assignedUserIds' => $resolvedAssignees['assignedUserIds'],
        'assignees' => $resolvedAssignees['assignees'],
        'notes' => array_key_exists('notes', $updates) ? trim((string) $updates['notes']) : $existing['notes'],
        'completedAt' => $completedAt,
        'updatedAt' => $now,
    ], $staffList);

    $database = admin_tasks_database();
    if ($database !== null) {
        try {
            admin_task_upsert_database($database, $updatedTask);
        } catch (Throwable $e) {
            error_log('[VieJap task update db] ' . $e->getMessage());
        }
    }

    $tasks[$foundIndex] = $updatedTask;
    admin_tasks_save($tasks);

    $actorName = $actorUser
        ? (string) (($actorUser['fullName'] ?? '') !== '' ? $actorUser['fullName'] : ($actorUser['username'] ?? 'Quản trị viên'))
        : 'Admin';

    admin_activity_log_create([
        'actorName' => $actorName,
        'actorRole' => (string) ($actorUser['roleName'] ?? 'Quản trị viên'),
        'action' => 'Cập nhật công việc: ' . $updatedTask['title'],
        'targetType' => 'task',
        'targetId' => $updatedTask['id'],
        'targetName' => $updatedTask['title'],
        'details' => 'Trạng thái: ' . $updatedTask['status'] . ' (' . $updatedTask['progressPercent'] . '%) | Phụ trách: ' . $updatedTask['assignedToName'],
    ]);

    if ($prevAssigneesName !== $updatedTask['assignedToName'] && !empty($updatedTask['assignedUserIds'])) {
        admin_notification_create([
            'eventType' => 'task.assigned',
            'category' => 'tasks',
            'title' => 'Điều chỉnh phân công: ' . $updatedTask['title'],
            'message' => 'Công việc được giao cho: ' . $updatedTask['assignedToName'],
            'actor' => ['id' => (string) ($actorUser['id'] ?? 'admin'), 'name' => $actorName, 'role' => 'Quản trị viên'],
            'target' => ['type' => 'task', 'id' => $updatedTask['id'], 'name' => $updatedTask['title'], 'url' => '/quan-tri-viejap?section=operations'],
            'priority' => $updatedTask['priority'],
            'recipientUserIds' => $updatedTask['assignedUserIds'],
        ]);
    }

    return $updatedTask;
}

function admin_task_delete(string $id, ?array $actorUser = null): ?array
{
    $targetId = trim($id);
    if ($targetId === '') {
        return null;
    }

    $tasks = admin_tasks_load();
    $deletedTask = null;
    $remaining = [];
    foreach ($tasks as $t) {
        if ($t['id'] === $targetId) {
            $deletedTask = $t;
            continue;
        }
        $remaining[] = $t;
    }

    if ($deletedTask === null) {
        return null;
    }

    $database = admin_tasks_database();
    if ($database !== null) {
        try {
            $stmt = $database->prepare('DELETE FROM admin_tasks WHERE id = :id');
            $stmt->execute(['id' => $targetId]);
        } catch (Throwable $e) {
            error_log('[VieJap task delete db] ' . $e->getMessage());
        }
    }

    admin_tasks_save($remaining);

    $actorName = $actorUser
        ? (string) (($actorUser['fullName'] ?? '') !== '' ? $actorUser['fullName'] : ($actorUser['username'] ?? 'Quản trị viên'))
        : 'Admin';

    admin_activity_log_create([
        'actorName' => $actorName,
        'actorRole' => (string) ($actorUser['roleName'] ?? 'Quản trị viên'),
        'action' => 'Xóa công việc: ' . $deletedTask['title'],
        'targetType' => 'task',
        'targetId' => $targetId,
        'targetName' => $deletedTask['title'],
        'details' => 'Đã xóa công việc giao cho ' . ($deletedTask['assignedToName'] ?? 'nhân viên') . '.',
    ]);

    return $deletedTask;
}

function admin_task_user_matches(array $task, string $userIdOrUsername): bool
{
    $needle = admin_staff_resolve_id(trim($userIdOrUsername));
    $rawNeedle = trim($userIdOrUsername);
    if ($needle === '' || $needle === 'all') {
        return true;
    }

    if (admin_staff_resolve_id((string) ($task['assignedTo'] ?? '')) === $needle || ($task['assignedTo'] ?? '') === $rawNeedle) {
        return true;
    }

    foreach ((array) ($task['assignedUserIds'] ?? []) as $uid) {
        if (admin_staff_resolve_id((string) $uid) === $needle || (string) $uid === $rawNeedle) {
            return true;
        }
    }

    foreach ((array) ($task['assignees'] ?? []) as $assignee) {
        $aUsername = (string) ($assignee['username'] ?? '');
        if ($aUsername !== '' && strcasecmp($aUsername, $rawNeedle) === 0) {
            return true;
        }
    }

    return false;
}

function admin_tasks_filter_by_user_scope(array $tasks, ?array $authUser): array
{
    if ($authUser === null) {
        return $tasks;
    }

    $calc = $authUser['_effectiveCalc'] ?? admin_user_effective_permissions($authUser);
    if (!empty($calc['isSuperAdmin'])) {
        return $tasks;
    }

    $scope = (string) ($calc['dataScope'] ?? 'all');
    if ($scope === 'all') {
        return $tasks;
    }

    $userId = (string) ($authUser['id'] ?? $authUser['username'] ?? '');
    $username = (string) ($authUser['username'] ?? '');
    $userDept = trim((string) ($authUser['department'] ?? ''));

    return array_values(array_filter($tasks, static function (array $task) use ($scope, $userId, $username, $userDept): bool {
        if (admin_task_user_matches($task, $userId) || ($username !== '' && admin_task_user_matches($task, $username))) {
            return true;
        }
        if (($task['assignedById'] ?? '') === $userId) {
            return true;
        }
        if (($scope === 'department' || $scope === 'team') && $userDept !== '') {
            foreach ((array) ($task['assignees'] ?? []) as $a) {
                if (strcasecmp(trim((string) ($a['department'] ?? '')), $userDept) === 0) {
                    return true;
                }
            }
        }
        return false;
    }));
}

function admin_tasks_list(array $filters = []): array
{
    $tasks = admin_tasks_load();
    $today = date('Y-m-d');
    $status = trim((string) ($filters['status'] ?? 'all'));
    $assignedTo = trim((string) ($filters['assignedTo'] ?? 'all'));
    $viewScope = trim((string) ($filters['viewScope'] ?? 'all'));
    $targetDate = admin_task_normalize_date($filters['date'] ?? null) ?? $today;
    $weekStart = admin_task_normalize_date($filters['weekStart'] ?? null);
    $search = mb_strtolower(trim((string) ($filters['search'] ?? '')), 'UTF-8');

    $weekEnd = null;
    if ($viewScope === 'week') {
        if ($weekStart === null) {
            $ts = strtotime($targetDate);
            $dayOfWeek = (int) date('N', $ts); // 1 = Mon .. 7 = Sun
            $weekStart = date('Y-m-d', strtotime('-' . ($dayOfWeek - 1) . ' days', $ts));
        }
        $weekEnd = date('Y-m-d', strtotime('+6 days', strtotime($weekStart)));
    }

    $result = [];
    foreach ($tasks as $task) {
        $tStatus = (string) ($task['status'] ?? 'chua_thuc_hien');
        $isOverdue = (bool) ($task['isOverdue'] ?? false);

        if ($status === 'overdue' && !$isOverdue) {
            continue;
        }
        if (($status === 'pending' || $status === 'incomplete') && $tStatus === 'hoan_thanh') {
            continue;
        }
        if (in_array($status, ['chua_thuc_hien', 'dang_thuc_hien', 'hoan_thanh'], true) && $tStatus !== $status) {
            continue;
        }

        if ($assignedTo !== 'all' && !admin_task_user_matches($task, $assignedTo)) {
            continue;
        }

        $tStart = (string) ($task['startDate'] ?? $today);
        $tEnd = (string) ($task['endDate'] ?? $tStart);

        if ($viewScope === 'today') {
            if (!($tStart <= $targetDate && $tEnd >= $targetDate)) {
                continue;
            }
        } elseif ($viewScope === 'week' && $weekStart !== null && $weekEnd !== null) {
            if (!($tStart <= $weekEnd && $tEnd >= $weekStart)) {
                continue;
            }
        }

        if ($search !== '') {
            $haystack = mb_strtolower(
                ($task['title'] ?? '') . ' ' .
                ($task['description'] ?? '') . ' ' .
                ($task['assignedToName'] ?? '') . ' ' .
                ($task['notes'] ?? ''),
                'UTF-8'
            );
            if (!str_contains($haystack, $search)) {
                continue;
            }
        }

        $result[] = $task;
    }

    // Sắp xếp từ trên xuống theo thứ tự thời gian gần nhất đến xa hơn
    $distanceAndAnchor = static function (array $task) use ($today): array {
        $startStr = admin_task_normalize_date($task['startDate'] ?? null) ?? '';
        $endStr = admin_task_normalize_date($task['endDate'] ?? ($task['dueAt'] ?? null)) ?? $startStr;
        if ($startStr === '' && $endStr === '') {
            return [PHP_INT_MAX, ''];
        }
        if ($startStr === '') {
            $startStr = $endStr;
        }
        if ($endStr === '' || $endStr < $startStr) {
            $endStr = $startStr;
        }

        $todayTs = strtotime($today . ' 00:00:00 UTC');
        $startTs = strtotime($startStr . ' 00:00:00 UTC');
        $endTs = strtotime($endStr . ' 00:00:00 UTC');
        if ($todayTs === false || $startTs === false || $endTs === false) {
            return [PHP_INT_MAX, $startStr];
        }

        if ($startTs <= $todayTs && $todayTs <= $endTs) {
            return [0, $today];
        }
        if ($endTs < $todayTs) {
            return [(int) round(($todayTs - $endTs) / 86400), $endStr];
        }
        return [(int) round(($startTs - $todayTs) / 86400), $startStr];
    };

    usort($result, static function (array $a, array $b) use ($distanceAndAnchor): int {
        [$distA, $anchorA] = $distanceAndAnchor($a);
        [$distB, $anchorB] = $distanceAndAnchor($b);
        if ($distA !== $distB) {
            return $distA <=> $distB;
        }

        if ($anchorA !== $anchorB) {
            return strcmp($anchorB, $anchorA);
        }

        $statusWeight = ['dang_thuc_hien' => 1, 'chua_thuc_hien' => 2, 'hoan_thanh' => 3];
        $wa = $statusWeight[$a['status'] ?? 'chua_thuc_hien'] ?? 2;
        $wb = $statusWeight[$b['status'] ?? 'chua_thuc_hien'] ?? 2;
        if ($wa !== $wb) {
            return $wa <=> $wb;
        }

        return strcmp(
            (string) ($b['updatedAt'] ?? ($b['createdAt'] ?? '')),
            (string) ($a['updatedAt'] ?? ($a['createdAt'] ?? ''))
        );
    });

    return $result;
}

// -------------------------------------------------------------
// OPERATIONS STATS
// -------------------------------------------------------------
function admin_operations_stats(string $currentUserId = '', ?array $scopedTasks = null): array
{
    require_once __DIR__ . '/_orders.php';
    require_once __DIR__ . '/_student_profiles.php';

    $orders = admin_job_orders_list(true);
    $activeOrdersCount = count(array_filter($orders, static fn ($o) => ($o['status'] ?? '') === 'published'));

    $profiles = admin_student_profiles_list();
    $pendingProfilesCount = count(array_filter($profiles, static fn ($p) => in_array($p['status'] ?? '', ['tiep_nhan', 'cho_duyet'], true)));
    $needsSupplementCount = count(array_filter($profiles, static fn ($p) => ($p['status'] ?? '') === 'can_bo_sung'));

    $tasks = $scopedTasks ?? admin_tasks_list();
    $today = date('Y-m-d');
    $totalTasksCount = count($tasks);
    $notStartedTasksCount = 0;
    $inProgressTasksCount = 0;
    $completedTasksCount = 0;
    $pendingTasksCount = 0;
    $overdueTasksCount = 0;
    $todayTasksCount = 0;

    foreach ($tasks as $task) {
        $st = (string) ($task['status'] ?? 'chua_thuc_hien');
        if ($st === 'hoan_thanh') {
            $completedTasksCount++;
        } else {
            $pendingTasksCount++;
            if ($st === 'dang_thuc_hien') {
                $inProgressTasksCount++;
            } else {
                $notStartedTasksCount++;
            }
            if (!empty($task['isOverdue'])) {
                $overdueTasksCount++;
            }
        }

        $tStart = (string) ($task['startDate'] ?? $today);
        $tEnd = (string) ($task['endDate'] ?? $tStart);
        if ($tStart <= $today && $tEnd >= $today) {
            $todayTasksCount++;
        }
    }

    $unreadNotificationsCount = admin_notifications_unread_count($currentUserId);
    $trashNotificationsCount = admin_notifications_trash_count($currentUserId);

    return [
        'unreadNotifications' => $unreadNotificationsCount,
        'trashNotifications' => $trashNotificationsCount,
        'pendingProfiles' => $pendingProfilesCount,
        'needsSupplementProfiles' => $needsSupplementCount,
        'activeOrders' => $activeOrdersCount,
        'totalOrders' => count($orders),
        'totalStudents' => count($profiles),
        'totalTasks' => $totalTasksCount,
        'notStartedTasks' => $notStartedTasksCount,
        'inProgressTasks' => $inProgressTasksCount,
        'completedTasks' => $completedTasksCount,
        'pendingTasks' => $pendingTasksCount,
        'overdueTasks' => $overdueTasksCount,
        'todayTasks' => $todayTasksCount,
        'lastUpdatedAt' => date('Y-m-d H:i:s'),
    ];
}

// -------------------------------------------------------------
// AUTO-SYNC INITIAL EVENTS FROM REAL RECORDS
// -------------------------------------------------------------
function admin_notifications_auto_sync_initial_events(): void
{
    $notificationsPath = admin_notifications_file_path();
    if (is_file($notificationsPath) && filesize($notificationsPath) > 10) {
        return; // Already initialized
    }

    require_once __DIR__ . '/_orders.php';
    require_once __DIR__ . '/_student_profiles.php';

    $orders = admin_job_orders_list(true);
    $profiles = admin_student_profiles_list();

    $initialNotifications = [];
    $initialActivities = [];
    $initialTasks = [];

    // Create notifications from existing job orders
    foreach ($orders as $order) {
        $createdAt = $order['createdAt'] ?? date('Y-m-d H:i:s');
        $initialNotifications[] = [
            'id' => admin_generate_uuid(),
            'eventType' => 'order.created',
            'category' => 'orders',
            'title' => 'Đơn hàng mới: ' . ($order['title'] ?? 'Đơn hàng Nhật Bản'),
            'message' => 'Đơn tuyển ' . ($order['orderCode'] ?? '') . ' tại ' . ($order['location'] ?? 'Nhật Bản') . ' - Lương: ' . ($order['salary'] ?? 'Hấp dẫn'),
            'actor' => ['id' => 'admin', 'name' => 'Quản trị viên', 'role' => 'Admin'],
            'target' => [
                'type' => 'order',
                'id' => (string) ($order['id'] ?? ''),
                'code' => (string) ($order['orderCode'] ?? ''),
                'name' => (string) ($order['title'] ?? ''),
                'url' => '/quan-tri-viejap?section=orders&id=' . ($order['id'] ?? ''),
            ],
            'priority' => ($order['isFeatured'] ?? false) ? 'high' : 'medium',
            'isRead' => false,
            'readAt' => null,
            'createdAt' => $createdAt,
            'metadata' => [
                'salary' => $order['salary'] ?? '',
                'location' => $order['location'] ?? '',
                'category' => $order['category'] ?? '',
            ],
        ];

        $initialActivities[] = [
            'id' => admin_generate_uuid(),
            'actorName' => 'Quản trị viên',
            'actorRole' => 'Admin',
            'action' => 'Đăng tải đơn hàng: ' . ($order['title'] ?? ''),
            'targetType' => 'order',
            'targetId' => (string) ($order['id'] ?? ''),
            'targetName' => (string) ($order['title'] ?? ''),
            'details' => 'Trạng thái: ' . ($order['status'] ?? 'published') . ' | Mã: ' . ($order['orderCode'] ?? ''),
            'changes' => [
                ['field' => 'status', 'fieldLabel' => 'Trạng thái', 'before' => null, 'after' => $order['status'] ?? 'published'],
                ['field' => 'salary', 'fieldLabel' => 'Mức lương', 'before' => null, 'after' => $order['salary'] ?? ''],
            ],
            'createdAt' => $createdAt,
        ];
    }

    // Create notifications and tasks from existing student profiles
    foreach ($profiles as $profile) {
        $createdAt = $profile['createdAt'] ?? date('Y-m-d H:i:s');
        $fullName = $profile['fullName'] ?? 'Học viên';
        $studentCode = $profile['studentCode'] ?? 'HV-000';

        $initialNotifications[] = [
            'id' => admin_generate_uuid(),
            'eventType' => 'student.submitted',
            'category' => 'students',
            'title' => 'Học viên nộp sơ yếu lý lịch: ' . $fullName,
            'message' => 'Học viên ' . $fullName . ' (' . $studentCode . ') vừa nộp sơ yếu lý lịch kèm tài liệu đính kèm.',
            'actor' => ['id' => 'student', 'name' => $fullName, 'role' => 'Học viên'],
            'target' => [
                'type' => 'student',
                'id' => (string) ($profile['id'] ?? ''),
                'code' => $studentCode,
                'name' => $fullName,
                'url' => '/quan-tri-viejap?section=students&id=' . ($profile['id'] ?? ''),
            ],
            'priority' => 'high',
            'isRead' => false,
            'readAt' => null,
            'createdAt' => $createdAt,
            'metadata' => [
                'phone' => $profile['phone'] ?? '',
                'status' => $profile['status'] ?? 'tiep_nhan',
            ],
        ];

        // Create initial pending task for profile verification
        if (in_array($profile['status'] ?? '', ['tiep_nhan', 'cho_duyet', 'can_bo_sung'], true)) {
            $staffList = admin_staff_list(true);
            $defaultAssignee = $staffList[0] ?? null;
            $assigneeId = !empty($profile['assignedTo'])
                ? (string) $profile['assignedTo']
                : ($defaultAssignee ? (string) $defaultAssignee['id'] : '');
            $assigneeName = !empty($profile['assignedStaffName'])
                ? (string) $profile['assignedStaffName']
                : ($defaultAssignee ? (string) $defaultAssignee['name'] : 'Chưa phân công');

            $initialTasks[] = [
                'id' => admin_generate_uuid(),
                'title' => 'Kiểm tra hồ sơ học viên ' . $fullName,
                'description' => 'Đối chiếu thông tin sơ yếu lý lịch, file Excel và kiểm tra bản scan PDF/ảnh của học viên ' . $fullName . '.',
                'category' => 'student_check',
                'priority' => 'high',
                'status' => ($profile['status'] === 'can_bo_sung') ? 'dang_thuc_hien' : 'chua_thuc_hien',
                'progressPercent' => ($profile['status'] === 'can_bo_sung') ? 50 : 0,
                'startDate' => substr((string) $createdAt, 0, 10),
                'endDate' => date('Y-m-d', strtotime($createdAt) + 86400 * 2),
                'targetType' => 'student',
                'targetId' => (string) ($profile['id'] ?? ''),
                'targetName' => $fullName,
                'targetUrl' => '/quan-tri-viejap?section=students&id=' . ($profile['id'] ?? ''),
                'assignedTo' => $assigneeId,
                'assignedToName' => $assigneeName,
                'assignedUserIds' => $assigneeId !== '' ? [$assigneeId] : [],
                'assignedBy' => 'Hệ thống',
                'dueAt' => date('Y-m-d H:i:s', strtotime($createdAt) + 86400 * 2),
                'completedAt' => null,
                'notes' => 'Ưu tiên kiểm tra số CMT/CCCD và thông tin gia đình.',
                'createdAt' => $createdAt,
                'updatedAt' => $createdAt,
            ];
        }
    }

    // Default welcome notification if empty
    if (empty($initialNotifications)) {
        $initialNotifications[] = [
            'id' => admin_generate_uuid(),
            'eventType' => 'system.welcome',
            'category' => 'system',
            'title' => 'Chào mừng đến Trung tâm điều hành Admin VieJap',
            'message' => 'Hệ thống điều hành và thông báo tự động đã sẵn sàng theo dõi toàn bộ hoạt động học viên và đơn hàng.',
            'actor' => ['id' => 'system', 'name' => 'Hệ thống VieJap', 'role' => 'System'],
            'target' => ['type' => 'system', 'id' => '', 'code' => 'VIEJAP-SYS', 'name' => 'Trung tâm điều hành', 'url' => '/quan-tri-viejap'],
            'priority' => 'medium',
            'isRead' => false,
            'readAt' => null,
            'createdAt' => date('Y-m-d H:i:s'),
            'metadata' => [],
        ];
    }

    admin_notifications_save($initialNotifications);
    if (!empty($initialActivities)) {
        admin_activity_logs_save($initialActivities);
    }
    if (!empty($initialTasks)) {
        admin_tasks_save($initialTasks);
    }
}

