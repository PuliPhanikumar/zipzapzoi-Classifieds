<?php
/**
 * ZipZapZoi Classifieds — Wanted Board API
 * GET /api/wanted.php        -> List wanted ads
 * POST /api/wanted.php       -> Create a wanted ad
 * DELETE /api/wanted.php?id= -> Delete a wanted ad
 */
require_once __DIR__ . '/config.php';
if (file_exists(__DIR__ . '/fcm_helper.php')) {
    require_once __DIR__ . '/fcm_helper.php';
}

try { getDB()->exec("ALTER TABLE users ADD COLUMN trusted_seller TINYINT(1) NOT NULL DEFAULT 0"); } catch(Exception $e) {}

// Auto-migrate schema for wanted_ads
try {
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS wanted_ads (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        title VARCHAR(255) NOT NULL,
        category VARCHAR(100) DEFAULT 'General',
        subcategory VARCHAR(100) DEFAULT NULL,
        description TEXT,
        budget_min DECIMAL(10,2) DEFAULT 0,
        budget_max DECIMAL(10,2) DEFAULT 0,
        location_state VARCHAR(100) DEFAULT NULL,
        location_city VARCHAR(100) DEFAULT NULL,
        dynamic_data JSON DEFAULT NULL,
        status ENUM('active', 'fulfilled', 'deleted') DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    
    // Auto-migrate existing table
    $db->exec("ALTER TABLE wanted_ads ADD COLUMN subcategory VARCHAR(100) DEFAULT NULL");
    $db->exec("ALTER TABLE wanted_ads ADD COLUMN location_state VARCHAR(100) DEFAULT NULL");
    $db->exec("ALTER TABLE wanted_ads ADD COLUMN dynamic_data JSON DEFAULT NULL");
} catch (Exception $e) { /* Ignore */ }

try {
    getDB()->exec("CREATE TABLE IF NOT EXISTS wanted_unlocks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        wanted_id INT UNSIGNED NOT NULL,
        seller_id INT UNSIGNED NOT NULL,
        payment_id VARCHAR(100) DEFAULT NULL,
        order_id VARCHAR(100) DEFAULT NULL,
        amount DECIMAL(10,2) DEFAULT 19.00,
        unlock_method ENUM('razorpay','plan_credit','pro_unlimited') DEFAULT 'razorpay',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_wanted_seller (wanted_id, seller_id),
        INDEX idx_wu_wanted (wanted_id),
        INDEX idx_wu_seller (seller_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (\Throwable $e) {}

const WANTED_UNLOCK_PRICE = 19;
const WANTED_MAX_UNLOCKS  = 10;

function maskPhoneNumber(?string $phone): ?string {
    $clean = preg_replace('/\D+/', '', (string)$phone);
    if (strlen($clean) < 6) return null;
    return substr($clean, 0, 2) . str_repeat('•', max(4, strlen($clean) - 4)) . substr($clean, -2);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

if ($method === 'GET') {
    $db = getDB();
    $viewer = getCurrentUser();
    $viewerId = $viewer ? (int)$viewer['id'] : 0;
    $viewerIsAdmin = $viewer && in_array($viewer['role'] ?? '', ['admin', 'super_admin']);

    // Check viewer lead credits / Pro status
    $viewerLeadCredits = 0;
    $viewerHasPro = false;
    if ($viewerId) {
        try {
            $qStmt = $db->prepare("SELECT plan_id, lead_credits, expires_at FROM user_quotas WHERE user_id = ?");
            $qStmt->execute([$viewerId]);
            $qRow = $qStmt->fetch();
            if ($qRow) {
                $notExpired = empty($qRow['expires_at']) || strtotime($qRow['expires_at']) > time();
                $viewerHasPro = ($qRow['plan_id'] === 'pro' && $notExpired);
                $viewerLeadCredits = $viewerHasPro ? 9999 : max(0, (int)($qRow['lead_credits'] ?? 0));
            }
        } catch (\Throwable $e) {}
    }

    $where = ["w.status = 'active'"];
    $params = [];
    
    if (!empty($_GET['city'])) {
        $where[] = "w.location_city LIKE ?";
        $params[] = '%' . trim($_GET['city']) . '%';
    }
    if (!empty($_GET['category']) && $_GET['category'] !== 'All') {
        $where[] = "w.category = ?";
        $params[] = trim($_GET['category']);
    }
    if (!empty($_GET['user_id'])) {
        $where[] = "w.user_id = ?";
        $params[] = (int)$_GET['user_id'];
    }
    if (!empty($_GET['id'])) {
        $where[] = "w.id = ?";
        $params[] = (int)$_GET['id'];
    }
    
    $whereSQL = implode(' AND ', $where);
    
    // Pagination
    $page  = max(1, (int)($_GET['page'] ?? 1));
    $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
    $offset = ($page - 1) * $limit;

    $sql = "SELECT w.*, u.name as buyer_name, u.avatar as buyer_avatar, u.phone as buyer_phone, u.trusted_seller 
            FROM wanted_ads w 
            JOIN users u ON u.id = w.user_id 
            WHERE {$whereSQL} 
            ORDER BY w.created_at DESC 
            LIMIT ? OFFSET ?";
            
    $stmt = $db->prepare($sql);
    $idx = 1;
    foreach ($params as $v) { $stmt->bindValue($idx++, $v); }
    $stmt->bindValue($idx++,  $limit,  PDO::PARAM_INT);
    $stmt->bindValue($idx++, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    // Fetch unlock counts & viewer unlock status in batch
    $unlockCounts = [];
    $viewerUnlockedMap = [];
    if (!empty($rows)) {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        try {
            $cStmt = $db->prepare("SELECT wanted_id, COUNT(*) AS cnt FROM wanted_unlocks WHERE wanted_id IN ($in) GROUP BY wanted_id");
            $cStmt->execute($ids);
            foreach ($cStmt->fetchAll() as $cr) {
                $unlockCounts[(int)$cr['wanted_id']] = (int)$cr['cnt'];
            }
            if ($viewerId) {
                $uStmt = $db->prepare("SELECT wanted_id FROM wanted_unlocks WHERE seller_id = ? AND wanted_id IN ($in)");
                $uStmt->execute(array_merge([$viewerId], $ids));
                foreach ($uStmt->fetchAll(PDO::FETCH_COLUMN) as $wid) {
                    $viewerUnlockedMap[(int)$wid] = true;
                }
            }
        } catch (\Throwable $e) {}
    }
    
    // Formatting + Server-side Contact Masking
    foreach ($rows as &$row) {
        $wid = (int)$row['id'];
        $row['id']            = $wid;
        $row['user_id']       = (int)$row['user_id'];
        $row['budget_min']    = (float)$row['budget_min'];
        $row['budget_max']    = (float)$row['budget_max'];
        $row['budget']        = (float)$row['budget_max'];
        $row['is_active']     = ($row['status'] === 'active');
        $row['buyer_avatar']  = toAbsoluteUrl($row['buyer_avatar'] ?? null);

        $isOwner    = ($viewerId && $viewerId === $row['user_id']);
        $isUnlocked = $isOwner || $viewerIsAdmin || !empty($viewerUnlockedMap[$wid]);
        $unlockCnt  = $unlockCounts[$wid] ?? 0;

        $row['is_unlocked']         = $isUnlocked;
        $row['unlock_price']        = WANTED_UNLOCK_PRICE;
        $row['unlocks_count']       = $unlockCnt;
        $row['max_unlocks']         = WANTED_MAX_UNLOCKS;
        $row['slots_left']          = max(0, WANTED_MAX_UNLOCKS - $unlockCnt);
        $row['phone_masked']        = maskPhoneNumber($row['buyer_phone'] ?? null);
        $row['viewer_lead_credits'] = $viewerLeadCredits;
        $row['viewer_has_pro']      = $viewerHasPro;

        if (!$isUnlocked) {
            $row['buyer_phone'] = null; // Zero-bypass: never leak real phone before ₹19 unlock
        }
    }
    unset($row);
    
    jsonOk($rows);
} elseif ($method === 'POST' && $action === 'unlock') {
    $user = requireAuth();
    $sellerId = (int)$user['id'];
    $b = getBody();
    $wantedId = (int)($b['wanted_id'] ?? 0);
    if (!$wantedId) jsonError('wanted_id is required.');

    $db = getDB();
    $wStmt = $db->prepare("SELECT w.*, u.name as buyer_name, u.phone as buyer_phone, u.fcm_token as buyer_fcm FROM wanted_ads w JOIN users u ON u.id = w.user_id WHERE w.id = ? AND w.status = 'active'");
    $wStmt->execute([$wantedId]);
    $wanted = $wStmt->fetch();
    if (!$wanted) jsonError('Wanted request not found or no longer active.', 404);

    if ((int)$wanted['user_id'] === $sellerId) {
        jsonOk([
            'is_unlocked' => true,
            'wanted_id'   => $wantedId,
            'buyer_phone' => $wanted['buyer_phone'],
            'buyer_name'  => $wanted['buyer_name'],
            'message'     => 'Own request'
        ]);
    }

    // Idempotent check: already unlocked by this seller
    $exStmt = $db->prepare("SELECT id FROM wanted_unlocks WHERE wanted_id = ? AND seller_id = ?");
    $exStmt->execute([$wantedId, $sellerId]);
    if ($exStmt->fetch()) {
        $cntStmt = $db->prepare("SELECT COUNT(*) FROM wanted_unlocks WHERE wanted_id = ?");
        $cntStmt->execute([$wantedId]);
        $cnt = (int)$cntStmt->fetchColumn();
        jsonOk([
            'is_unlocked' => true,
            'wanted_id'   => $wantedId,
            'buyer_phone' => $wanted['buyer_phone'],
            'buyer_name'  => $wanted['buyer_name'],
            'slots_left'  => max(0, WANTED_MAX_UNLOCKS - $cnt),
            'message'     => 'Already unlocked.'
        ]);
    }

    // Anti-spam lead cap check
    $cntStmt = $db->prepare("SELECT COUNT(*) FROM wanted_unlocks WHERE wanted_id = ?");
    $cntStmt->execute([$wantedId]);
    $currentUnlocks = (int)$cntStmt->fetchColumn();
    if ($currentUnlocks >= WANTED_MAX_UNLOCKS) {
        jsonError('All ' . WANTED_MAX_UNLOCKS . ' seller slots for this buyer request have been claimed.', 409);
    }

    $rzpPaymentId = clean($b['razorpay_payment_id'] ?? '');
    $rzpOrderId   = clean($b['razorpay_order_id']   ?? '');
    $rzpSignature = clean($b['razorpay_signature']  ?? '');
    $usePlanCredit = !empty($b['use_plan_credit']);

    $unlockMethod = 'razorpay';
    $paidAmount   = (float)WANTED_UNLOCK_PRICE;

    if ($usePlanCredit && !$rzpPaymentId) {
        $qStmt = $db->prepare("SELECT plan_id, lead_credits, expires_at FROM user_quotas WHERE user_id = ?");
        $qStmt->execute([$sellerId]);
        $qRow = $qStmt->fetch();
        $notExpired = $qRow && (empty($qRow['expires_at']) || strtotime($qRow['expires_at']) > time());
        $isPro = $qRow && $qRow['plan_id'] === 'pro' && $notExpired;
        $credits = $qRow ? (int)($qRow['lead_credits'] ?? 0) : 0;

        if ($isPro) {
            $unlockMethod = 'pro_unlimited';
            $paidAmount   = 0.0;
        } elseif ($credits > 0) {
            $db->prepare("UPDATE user_quotas SET lead_credits = GREATEST(0, lead_credits - 1) WHERE user_id = ? AND lead_credits > 0")->execute([$sellerId]);
            $unlockMethod = 'plan_credit';
            $paidAmount   = 0.0;
        } else {
            jsonError('No lead credits remaining. Please pay ₹' . WANTED_UNLOCK_PRICE . ' or upgrade your plan.', 402);
        }
    } else {
        if (!$rzpPaymentId || !$rzpOrderId || !$rzpSignature) {
            jsonError('Razorpay payment verification details are required.', 402);
        }
        if (!verifyRazorpaySignature($rzpOrderId, $rzpPaymentId, $rzpSignature)) {
            jsonError('Payment verification failed. Invalid Razorpay signature.', 400);
        }
        // Record ₹19 transaction in transactions table for admin revenue & user history
        try {
            $db->prepare(
                "INSERT INTO transactions (user_id, plan_id, plan_name, amount, razorpay_payment_id, razorpay_order_id, status, payment_method)
                 VALUES (?, 'lead_unlock', ?, ?, ?, ?, 'success', 'razorpay')"
            )->execute([$sellerId, 'Buyer Lead Unlock #' . $wantedId, $paidAmount, $rzpPaymentId, $rzpOrderId]);
        } catch (\Throwable $e) {}
    }

    $db->prepare(
        "INSERT INTO wanted_unlocks (wanted_id, seller_id, payment_id, order_id, amount, unlock_method)
         VALUES (?, ?, ?, ?, ?, ?)"
    )->execute([$wantedId, $sellerId, $rzpPaymentId ?: null, $rzpOrderId ?: null, $paidAmount, $unlockMethod]);

    // Notify buyer that a verified seller unlocked their request
    $sellerName = $user['name'] ?: 'A seller';
    try {
        $db->prepare("INSERT INTO user_notifications (user_id, type, title, message, link) VALUES (?, 'wanted_unlock', ?, ?, ?)")
           ->execute([(int)$wanted['user_id'], 'Seller Matched Your Request! 🎯', "$sellerName unlocked your request \"{$wanted['title']}\" and may reach out shortly.", 'Wanted Detail.html?id=' . $wantedId]);
        if (!empty($wanted['buyer_fcm'])) {
            sendFcmPush($wanted['buyer_fcm'], 'Seller Matched Your Request! 🎯', "$sellerName is interested in \"{$wanted['title']}\".", ['type' => 'wanted_unlock', 'wanted_id' => (string)$wantedId]);
        }
    } catch (\Throwable $e) {}

    jsonOk([
        'is_unlocked' => true,
        'wanted_id'   => $wantedId,
        'buyer_phone' => $wanted['buyer_phone'],
        'buyer_name'  => $wanted['buyer_name'],
        'slots_left'  => max(0, WANTED_MAX_UNLOCKS - ($currentUnlocks + 1)),
        'unlock_method' => $unlockMethod,
        'message'     => 'Contact & chat unlocked successfully!'
    ]);
} elseif ($method === 'POST') {
    $user = requireAuth();
    $body = getBody();
    
    $title       = trim($body['title'] ?? '');
    $category    = trim($body['category'] ?? 'General');
    $subcategory = trim($body['subcategory'] ?? '');
    $desc        = trim($body['description'] ?? '');
    $min         = (float)($body['budget_min'] ?? 0);
    $max         = (float)($body['budget_max'] ?? 0);
    $state       = trim($body['location_state'] ?? '');
    $city        = trim($body['location_city'] ?? '');
    
    $dynamic_data = null;
    if (isset($body['dynamic_data']) && is_array($body['dynamic_data'])) {
        $dynamic_data = json_encode($body['dynamic_data'], JSON_UNESCAPED_UNICODE);
    }
    
    if (!$title) jsonError('Title is required.');
    
    // Auto-adjust budget ranges smoothly
    if ($max <= 0 && $min > 0) {
        $max = $min;
    } elseif ($min > 0 && $max > 0 && $max < $min) {
        $temp = $min;
        $min = $max;
        $max = $temp;
    }

    $db = getDB();
    
    // Rate limit: max 5 active wanted ads per user
    $activeCount = $db->prepare("SELECT COUNT(*) FROM wanted_ads WHERE user_id = ? AND status = 'active'");
    $activeCount->execute([$user['id']]);
    if ((int)$activeCount->fetchColumn() >= 5) {
        jsonError('You can have a maximum of 5 active wanted requests at a time. Please delete older ones first.');
    }

    $stmt = $db->prepare("INSERT INTO wanted_ads (user_id, title, category, subcategory, description, budget_min, budget_max, location_state, location_city, dynamic_data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$user['id'], $title, $category, $subcategory, $desc, $min, $max, $state, $city, $dynamic_data]);
    $newId = (int)$db->lastInsertId();

    $newRowStmt = $db->prepare("SELECT w.*, u.name as buyer_name, u.avatar as buyer_avatar, u.phone as buyer_phone, u.trusted_seller 
                                FROM wanted_ads w 
                                JOIN users u ON u.id = w.user_id 
                                WHERE w.id = ?");
    $newRowStmt->execute([$newId]);
    $created = $newRowStmt->fetch();
    if ($created) {
        $created['id']         = (int)$created['id'];
        $created['budget_min'] = (float)$created['budget_min'];
        $created['budget_max'] = (float)$created['budget_max'];
        $created['budget']     = (float)$created['budget_max'];
        $created['user_id']    = (int)$created['user_id'];
        $created['is_active']  = ($created['status'] === 'active');
        $created['buyer_avatar'] = toAbsoluteUrl($created['buyer_avatar'] ?? null);
    }

    jsonOk($created ?: [
        'id'          => $newId,
        'title'       => $title,
        'category'    => $category,
        'budget_min'  => $min,
        'budget_max'  => $max,
        'budget'      => $max,
        'message'     => 'Buyer demand posted successfully!'
    ]);
} elseif ($method === 'PUT') {
    $user = requireAuth();
    $body = getBody();

    $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
    if (!$id) jsonError('Demand ID required', 400);

    $db = getDB();
    $chk = $db->prepare("SELECT id FROM wanted_ads WHERE id = ? AND user_id = ? AND status != 'deleted'");
    $chk->execute([$id, $user['id']]);
    if (!$chk->fetch()) {
        jsonError('Wanted ad not found or not owned by you', 404);
    }

    $title       = isset($body['title']) ? trim($body['title']) : null;
    $category    = isset($body['category']) ? trim($body['category']) : null;
    $subcategory = isset($body['subcategory']) ? trim($body['subcategory']) : null;
    $desc        = isset($body['description']) ? trim($body['description']) : null;
    $min         = isset($body['budget_min']) ? (float)$body['budget_min'] : null;
    $max         = isset($body['budget_max']) ? (float)$body['budget_max'] : null;
    $state       = isset($body['location_state']) ? trim($body['location_state']) : null;
    $city        = isset($body['location_city']) ? trim($body['location_city']) : null;

    $sets = [];
    $params = [];
    if ($title !== null && $title !== '') { $sets[] = "title = ?"; $params[] = $title; }
    if ($category !== null) { $sets[] = "category = ?"; $params[] = $category; }
    if ($subcategory !== null) { $sets[] = "subcategory = ?"; $params[] = $subcategory; }
    if ($desc !== null) { $sets[] = "description = ?"; $params[] = $desc; }
    if ($min !== null) { $sets[] = "budget_min = ?"; $params[] = $min; }
    if ($max !== null) { $sets[] = "budget_max = ?"; $params[] = $max; }
    if ($state !== null) { $sets[] = "location_state = ?"; $params[] = $state; }
    if ($city !== null) { $sets[] = "location_city = ?"; $params[] = $city; }

    if (!empty($sets)) {
        $params[] = $id;
        $params[] = $user['id'];
        $db->prepare("UPDATE wanted_ads SET " . implode(', ', $sets) . " WHERE id = ? AND user_id = ?")->execute($params);
    }

    $updatedStmt = $db->prepare("SELECT w.*, u.name as buyer_name, u.avatar as buyer_avatar, u.phone as buyer_phone, u.trusted_seller 
                                 FROM wanted_ads w 
                                 JOIN users u ON u.id = w.user_id 
                                 WHERE w.id = ?");
    $updatedStmt->execute([$id]);
    $updated = $updatedStmt->fetch();
    if ($updated) {
        $updated['id']         = (int)$updated['id'];
        $updated['budget_min'] = (float)$updated['budget_min'];
        $updated['budget_max'] = (float)$updated['budget_max'];
        $updated['budget']     = (float)$updated['budget_max'];
        $updated['user_id']    = (int)$updated['user_id'];
        $updated['is_active']  = ($updated['status'] === 'active');
        $updated['buyer_avatar'] = toAbsoluteUrl($updated['buyer_avatar'] ?? null);
    }
    jsonOk($updated ?: ['message' => 'Wanted ad updated successfully.']);
} elseif ($method === 'DELETE') {
    $user = requireAuth();
    $id = $_GET['id'] ?? null;
    if (!$id) jsonError('Ad ID required');
    
    $db = getDB();
    $stmt = $db->prepare("UPDATE wanted_ads SET status = 'deleted' WHERE id = ? AND user_id = ?");
    $stmt->execute([$id, $user['id']]);
    jsonOk(['message' => 'Wanted ad deleted']);
} else {
    jsonError('Method not allowed', 405);
}
