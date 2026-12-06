<?php
/**
 * ZipZapZoi Classifieds — Listings API
 * GET    /api/listings.php              → all listings (with filters)
 * GET    /api/listings.php?id=X         → single listing
 * POST   /api/listings.php              → create listing
 * PUT    /api/listings.php?id=X         → update listing
 * DELETE /api/listings.php?id=X         → delete listing
 */
require_once __DIR__ . '/config.php';

// Auto-migrate schema for missing columns (to prevent 500 errors)
try { 
    $db = getDB();
    // Only run if column doesn't exist
    $cols = $db->query("SHOW COLUMNS FROM listings")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('original_price', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN original_price DECIMAL(10,2) NULL DEFAULT NULL AFTER price");
    if (!in_array('lat', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN lat DECIMAL(10, 8) NULL AFTER location_area");
    if (!in_array('lng', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN lng DECIMAL(11, 8) NULL AFTER lat");
    if (!in_array('is_story', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN is_story TINYINT(1) NOT NULL DEFAULT 0");
    if (!in_array('video_url', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN video_url VARCHAR(255) NULL");
    if (!in_array('is_highlight', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN is_highlight TINYINT(1) NOT NULL DEFAULT 0");
    if (!in_array('is_top', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN is_top TINYINT(1) NOT NULL DEFAULT 0");
    if (!in_array('hide_phone', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN hide_phone TINYINT(1) NOT NULL DEFAULT 0");
    if (!in_array('allow_whatsapp', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN allow_whatsapp TINYINT(1) NOT NULL DEFAULT 0");
    if (!in_array('contact_phone', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN contact_phone VARCHAR(20) NULL");
    if (!in_array('boosted', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN boosted TINYINT(1) NOT NULL DEFAULT 0");
    if (!in_array('boosted_until', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN boosted_until DATETIME NULL");
    if (!in_array('view_count', $cols)) $db->exec("ALTER TABLE listings ADD COLUMN view_count INT NOT NULL DEFAULT 0");
} catch (Exception $e) {}

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    $override = $_POST['_method'] ?? $_GET['_method'] ?? $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? '';
    if (strtoupper($override) === 'PUT') {
        $method = 'PUT';
    }
}
$id     = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : null);



switch ($method) {
    case 'GET':
        if (isset($_GET['action']) && $_GET['action'] === 'stats') getStats();
        elseif (isset($_GET['action']) && $_GET['action'] === 'similar_titles') getSimilarTitles();
        elseif ($id) getOne($id);
        else getAll();
        break;
    case 'POST':   createListing();                  break;
    case 'PUT':    $id ? updateListing($id) : jsonError('id required'); break;
    case 'DELETE': $id ? deleteListing($id) : jsonError('id required'); break;
    default:       jsonError('Method not allowed', 405);
}

// ─────────────────────────────────────────────────────────────────────
// GET ALL — with filters: category, subcategory, city, state, search,
//           min_price, max_price, sort, status, user_id, page, limit
// ─────────────────────────────────────────────────────────────────────
function getAll(): void {
    $db     = getDB();
    $requestedStatus = $_GET['status'] ?? 'active';
    // my_listings=1 means the owner wants to see ALL their own listings (all statuses)
    $isMyListings = !empty($_GET['my_listings']);

    // status=all OR my_listings=1: show all statuses for the authenticated owner
    $ownerId = null;
    if ($requestedStatus === 'all' || $isMyListings) {
        $currentUser = getCurrentUser();
        $ownerId = $currentUser ? (int)$currentUser['id'] : null;
    }

    if (($requestedStatus === 'all' || $isMyListings) && $ownerId) {
        // No status filter — owner sees all their listings (pending, active, expired, sold)
        $where  = ['l.user_id = :owner_uid'];
        $params = [':owner_uid' => $ownerId];
    } else {
        $where  = ['l.status = :status'];
        $params = [':status' => $requestedStatus];
        // Auto-filter: don't show expired listings in public active search
        if ($requestedStatus === 'active') {
            $where[] = '(l.expires_at IS NULL OR l.expires_at > NOW())';
        }
    }

    if (!empty($_GET['category'])) {
        $where[] = 'l.category = :cat';
        $params[':cat'] = $_GET['category'];
    }
    if (!empty($_GET['subcategory'])) {
        $where[] = 'l.subcategory = :subcat';
        $params[':subcat'] = $_GET['subcategory'];
    }
    if (!empty($_GET['city'])) {
        $where[] = 'l.location_city LIKE :city';
        $params[':city'] = '%' . $_GET['city'] . '%';
    }
    if (!empty($_GET['state'])) {
        $where[] = 'l.location_state = :state';
        $params[':state'] = $_GET['state'];
    }
    // Accept both ?search= and ?q= (map page uses ?q=)
    $searchTerm = $_GET['search'] ?? $_GET['q'] ?? '';
    if (!empty($searchTerm)) {
        $where[] = '(l.title LIKE :q OR l.description LIKE :q2 OR l.category LIKE :q3)';
        $params[':q']  = '%' . $searchTerm . '%';
        $params[':q2'] = '%' . $searchTerm . '%';
        $params[':q3'] = '%' . $searchTerm . '%';
    }
    if (!empty($_GET['min_price'])) {
        $where[] = 'l.price >= :minp';
        $params[':minp'] = (float)$_GET['min_price'];
    }
    if (!empty($_GET['max_price'])) {
        $where[] = 'l.price <= :maxp';
        $params[':maxp'] = (float)$_GET['max_price'];
    }
    if (!empty($_GET['user_id'])) {
        $where[] = 'l.user_id = :uid';
        $params[':uid'] = (int)$_GET['user_id'];
    } elseif (!empty($_GET['seller_id'])) {
        $where[] = 'l.user_id = :uid';
        $params[':uid'] = (int)$_GET['seller_id'];
    }
    if (!empty($_GET['my_listings'])) {
        $currentUser = getCurrentUser();
        if ($currentUser) {
            $where[] = 'l.user_id = :my_uid';
            $params[':my_uid'] = (int)$currentUser['id'];
        } else {
            jsonError('Not logged in', 401);
        }
    }
    // favorites=1: return only listings that the current user has favorited
    if (!empty($_GET['favorites'])) {
        $currentUser = getCurrentUser();
        if ($currentUser) {
            $where[] = 'l.id IN (SELECT listing_id FROM favorites WHERE user_id = :fav_uid)';
            $params[':fav_uid'] = (int)$currentUser['id'];
            // Remove status filter so favorited listings show even if expired/sold
            $where = array_filter($where, fn($w) => !str_starts_with($w, 'l.status'));
            $params = array_filter($params, fn($k) => $k !== ':status', ARRAY_FILTER_USE_KEY);
        } else {
            jsonError('Not logged in', 401);
        }
    }
    if (isset($_GET['is_story'])) {
        $where[] = 'l.is_story = :is_story';
        $params[':is_story'] = (int)$_GET['is_story'];
    }

    // Sorting
    $sortMap = [
        'newest'    => 'l.created_at DESC',
        'oldest'    => 'l.created_at ASC',
        'price_asc' => 'l.price ASC',
        'price_high'=> 'l.price DESC',
        'price_low' => 'l.price ASC',
        'price_desc'=> 'l.price DESC',
        'popular'   => 'l.views DESC',
        'trending'  => '(l.views + (SELECT COUNT(*) FROM favorites fv WHERE fv.listing_id = l.id) * 3) DESC, l.created_at DESC',
    ];
    $sort = $sortMap[$_GET['sort'] ?? 'newest'] ?? 'l.created_at DESC';

    // Geo-Search (Near Me) logic
    $distanceSelect = '';
    $havingSQL = '';
    if (!empty($_GET['lat']) && !empty($_GET['lng'])) {
        $lat = (float)$_GET['lat'];
        $lng = (float)$_GET['lng'];
        $radius = !empty($_GET['radius']) ? (float)$_GET['radius'] : 50; // default 50km

        // Haversine formula using safe numeric literals to prevent PDO parameter reuse error (HY093)
        $distanceSelect = ", (6371 * acos(LEAST(1.0, GREATEST(-1.0, cos(radians({$lat})) * cos(radians(IFNULL(l.lat, {$lat}))) * cos(radians(IFNULL(l.lng, {$lng})) - radians({$lng})) + sin(radians({$lat})) * sin(radians(IFNULL(l.lat, {$lat}))))))) AS distance";
        $havingSQL = "HAVING distance <= {$radius}";

        // Override sort to distance if 'sort' not explicitly passed
        if (empty($_GET['sort'])) {
            $sort = 'CASE WHEN l.lat IS NOT NULL AND l.lng IS NOT NULL THEN 0 ELSE 1 END ASC, distance ASC, l.created_at DESC';
        }
    }

    // Pagination
    $page  = max(1, (int)($_GET['page'] ?? 1));
    $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
    $offset = ($page - 1) * $limit;

    $whereSQL = implode(' AND ', $where);
    $sql = "SELECT l.*, u.id AS seller_id, u.name AS seller_name, u.avatar AS seller_avatar,
                   u.city AS seller_city, u.phone AS seller_phone, u.trusted_seller AS seller_trusted,
                   (SELECT COUNT(*) FROM favorites f WHERE f.listing_id = l.id) AS favorite_count,
                   (l.boosted = 1 AND l.boosted_until > NOW()) AS is_boosted_active,
                   (l.original_price IS NOT NULL AND l.original_price > l.price) AS is_price_drop
                   {$distanceSelect}
            FROM listings l
            JOIN users u ON u.id = l.user_id
            WHERE {$whereSQL}
            {$havingSQL}
            ORDER BY is_boosted_active DESC, {$sort}
            LIMIT :limit OFFSET :offset";

    try {
        $stmt = $db->prepare($sql);
        foreach ($params as $k => $v) $stmt->bindValue($k, $v);
        $stmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        // Count total for pagination
        if ($havingSQL !== '') {
            $countSQL = "SELECT COUNT(*) FROM (SELECT l.id, l.lat, l.lng {$distanceSelect} FROM listings l JOIN users u ON u.id = l.user_id WHERE {$whereSQL} {$havingSQL}) AS sub";
        } else {
            $countSQL = "SELECT COUNT(*) FROM listings l JOIN users u ON u.id = l.user_id WHERE {$whereSQL}";
        }
        $cstmt = $db->prepare($countSQL);
        foreach ($params as $k => $v) $cstmt->bindValue($k, $v);
        $cstmt->execute();
        $total = (int)$cstmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('getAll SQL error: ' . $e->getMessage());
        jsonError('Query error: ' . $e->getMessage() . ' [SQL: ' . substr($sql, 0, 300) . '...]', 500);
    }

    // Decode JSON fields — cast ALL boolean fields so Android gets true/false not 0/1
    foreach ($rows as &$row) {
        $row['title']           = html_entity_decode(html_entity_decode($row['title'] ?? '', ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $row['description']     = html_entity_decode(html_entity_decode($row['description'] ?? '', ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $row['title']         = html_entity_decode(html_entity_decode($row['title'] ?? '', ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $row['description']   = html_entity_decode(html_entity_decode($row['description'] ?? '', ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $row['images'] = normalizeImagesArray(json_decode($row['images'] ?? '[]', true) ?: []);
        $row['fields'] = json_decode($row['fields'] ?? '{}', true) ?: [];
        $row['price']           = (float)$row['price'];
        $row['id']              = (int)$row['id'];
        $row['user_id']         = (int)$row['user_id'];
        $row['seller_id']       = (int)($row['seller_id'] ?? $row['user_id']);
        $row['views']           = (int)($row['views'] ?? 0);
        $row['favorite_count']  = (int)($row['favorite_count'] ?? 0);
        $row['is_story']        = (int)($row['is_story'] ?? 0);
        // Cast every TINYINT(1) boolean to true/false — prevents Android IllegalStateException
        $row['is_boosted_active'] = !empty($row['is_boosted_active']);
        $row['is_boosted']      = !empty($row['boosted'] ?? $row['is_boosted'] ?? false);
        $row['is_featured']     = !empty($row['is_featured']);
        $row['is_urgent']       = !empty($row['is_urgent']);
        $row['is_negotiable']   = !empty($row['is_negotiable'] ?? false);
        $row['is_highlight']    = !empty($row['is_highlight']);
        $row['is_top']          = !empty($row['is_top']);
        $row['hide_phone']      = !empty($row['hide_phone']);
        $row['allow_whatsapp']  = !empty($row['allow_whatsapp']);
        $row['is_price_drop']   = !empty($row['is_price_drop']);
        $row['seller_trusted']  = !empty($row['seller_trusted']);
        $row['seller_verified'] = !empty($row['is_verified'] ?? $row['seller_verified'] ?? false);
        $row['is_favorite']     = !empty($row['is_favorite']);
        if (array_key_exists('seller_avatar', $row)) {
            $row['seller_avatar'] = toAbsoluteUrl($row['seller_avatar']);
        }
    }

    jsonOk([
        'listings'   => $rows,
        'total'      => $total,
        'page'       => $page,
        'limit'      => $limit,
        'total_pages'=> (int)ceil($total / $limit),
    ]);
}

// ─────────────────────────────────────────────────────────────────────
// GET ONE
// ─────────────────────────────────────────────────────────────────────
function getOne(int $id): void {
    $db   = getDB();
    $stmt = $db->prepare(
        'SELECT l.*, u.id AS seller_id, u.name AS seller_name, u.email AS seller_email,
                u.phone AS seller_phone, u.avatar AS seller_avatar,
                u.city AS seller_city, u.state AS seller_state,
                u.created_at AS seller_since, u.is_verified AS seller_is_verified, u.trusted_seller AS seller_trusted
         FROM listings l
         JOIN users u ON u.id = l.user_id
         WHERE l.id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonError('Listing not found.', 404);

    // Increment view counter (not for owner)
    $currentViewer = getCurrentUser();
    if (!$currentViewer || (int)$currentViewer['id'] !== (int)$row['user_id']) {
        try {
            $db->prepare('UPDATE listings SET views = views + 1 WHERE id = ?')->execute([$id]);
            $row['views']++;
        } catch(Exception $e) {}
    }

    $row['title']         = html_entity_decode(html_entity_decode($row['title'] ?? '', ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $row['description']   = html_entity_decode(html_entity_decode($row['description'] ?? '', ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $row['images'] = normalizeImagesArray(json_decode($row['images'] ?? '[]', true) ?: []);
    $row['seller_avatar'] = toAbsoluteUrl($row['seller_avatar'] ?? null);
    $row['fields'] = json_decode($row['fields'] ?? '{}', true) ?: [];
    $row['price']  = (float)$row['price'];
    $row['id']     = (int)$row['id'];
    $row['user_id'] = (int)($row['user_id'] ?? 0);
    $row['seller_id'] = (int)($row['seller_id'] ?? $row['user_id']);

    // Seller follower count
    try {
        $fStmt = $db->prepare("SELECT COUNT(*) FROM user_follows WHERE following_id = ?");
        $fStmt->execute([$row['user_id']]);
        $row['seller_followers'] = (int)$fStmt->fetchColumn();
    } catch (\Throwable $e) {
        $row['seller_followers'] = 0;
    }
    $row['is_highlight']   = !empty($row['is_highlight']);
    $row['is_top']         = !empty($row['is_top']);
    $row['hide_phone']     = !empty($row['hide_phone']);
    $row['allow_whatsapp'] = !empty($row['allow_whatsapp']);
    $row['seller_trusted'] = !empty($row['seller_trusted']);
    $row['is_price_drop']  = isset($row['original_price']) && $row['original_price'] > $row['price'];
    $row['is_boosted_active'] = !empty($row['boosted']) && !empty($row['boosted_until']) && strtotime($row['boosted_until']) > time();
    $row['is_boosted']     = !empty($row['boosted']);
    $row['is_featured']    = !empty($row['is_featured'] ?? false);
    $row['is_urgent']      = !empty($row['is_urgent'] ?? false);
    $row['is_story']       = (int)($row['is_story'] ?? 0);

    // Similar listings
    $sim = $db->prepare(
        'SELECT id, title, price, images, location_city FROM listings
         WHERE category = ? AND id != ? AND status = ? AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 6'
    );
    $sim->execute([$row['category'], $id, 'active']);
    $similar = $sim->fetchAll();
    foreach ($similar as &$s) {
        $imgs = normalizeImagesArray(json_decode($s['images'] ?? '[]', true) ?: []);
        $s['thumbnail'] = $imgs[0] ?? null;
        unset($s['images']);
    }
    $row['similar'] = $similar;

    jsonOk($row);
}

// ─────────────────────────────────────────────────────────────────────
// CREATE LISTING
// ─────────────────────────────────────────────────────────────────────
function createListing(): void {
    $user = requireAuth();
    $b    = getBody();

    $title    = clean($b['title']    ?? '');
    $category = clean($b['category'] ?? '');
    $description = clean($b['description'] ?? '');
    $price = (float)($b['price'] ?? 0);
    
    if (!$title)    jsonError('Title is required.');
    if (!$category) jsonError('Category is required.');
    if (!$description) jsonError('Description is required.');
    if ($price < 0) jsonError('Price must be greater than or equal to 0.');

    $db = getDB();
    $uid = (int)$user['id'];

    // --- SCHEMA VALIDATION (Case-insensitive & Slug/ID resilient) ---
    $schemaStmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'classifieds_schema'");
    $schemaJson = $schemaStmt->fetchColumn();
    $schema = json_decode($schemaJson, true);
    if ($schema && isset($schema['categories']) && is_array($schema['categories'])) {
        $inputCat = strtolower(trim($category));
        $normalizedCat = null;
        foreach ($schema['categories'] as $sc) {
            $catLabel = trim($sc['label'] ?? '');
            $catId    = strtolower(trim($sc['id'] ?? ''));
            $catSlug  = strtolower(trim($sc['slug'] ?? ''));
            if ($inputCat === strtolower($catLabel) || $inputCat === $catId || ($catSlug !== '' && $inputCat === $catSlug)) {
                $normalizedCat = $catLabel;
                break;
            }
        }
        if ($normalizedCat !== null) {
            $category = $normalizedCat;
        } else if (!empty($category)) {
            // Graceful fallback: capitalize readable words so user is never blocked
            $category = ucwords(str_replace(['_', '-'], ' ', $category));
        }
    }


    // ── Duplicate Detection ──────────────────────────────────────────
    if (!empty($user['phone'])) {
        $dupStmt = $db->prepare("
            SELECT l.id 
            FROM listings l
            JOIN users u ON l.user_id = u.id
            WHERE l.title = ? 
              AND u.phone = ?
              AND l.created_at > DATE_SUB(NOW(), INTERVAL 30 DAY)
        ");
        $dupStmt->execute([$title, $user['phone']]);
    } else {
        $dupStmt = $db->prepare("SELECT id FROM listings WHERE user_id = ? AND title = ? AND created_at > DATE_SUB(NOW(), INTERVAL 30 DAY)");
        $dupStmt->execute([$uid, $title]);
    }
    
    if ($dupStmt->fetch()) {
        jsonError('Duplicate ad detected. An ad with this title was already posted from your phone number recently.');
    }

    // ── Ensure uploads directory exists ──────────────────────────────
    $uploadDir = UPLOAD_DIR;
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }

    // ── Auto-create quota row for new users (3 free ads to start) ───
    $qStmt = $db->prepare(
        'SELECT ads_remaining, expires_at, monthly_free_granted FROM user_quotas WHERE user_id = ?'
    );
    $qStmt->execute([$uid]);
    $quota = $qStmt->fetch();

    if (!$quota) {
        // Brand-new user: give them 6 free starter ads (30 days)
        $initExp = date('Y-m-d H:i:s', strtotime('+30 days'));
        $db->prepare(
            'INSERT INTO user_quotas (user_id, ads_remaining, total_granted, plan_id, plan_name, expires_at, monthly_free_granted)
             VALUES (?, 6, 6, "new_user_free", "New User Free", ?, NULL)
             ON DUPLICATE KEY UPDATE user_id = user_id'
        )->execute([$uid, $initExp]);
        $qStmt->execute([$uid]);
        $quota = $qStmt->fetch();
    }

    // Monthly free ad grant: 1 free ad per calendar month per account
    $thisMonth = date('Y-m');
    if ($quota && ($quota['monthly_free_granted'] ?? '') !== $thisMonth) {
        $nextMonthExp = date('Y-m-d H:i:s', strtotime('+30 days'));
        $db->prepare(
            'UPDATE user_quotas
             SET ads_remaining = ads_remaining + 1,
                 total_granted = total_granted + 1,
                 monthly_free_granted = ?,
                 expires_at = GREATEST(IFNULL(expires_at, "2000-01-01"), ?)
             WHERE user_id = ?'
        )->execute([$thisMonth, $nextMonthExp, $uid]);
        $quota['ads_remaining'] = ($quota['ads_remaining'] ?? 0) + 1;
        if (empty($quota['expires_at']) || strtotime($quota['expires_at']) < strtotime($nextMonthExp)) {
            $quota['expires_at'] = $nextMonthExp;
        }
    }

    if (!$quota) {
        jsonError('Could not create quota. Please contact support.');
    }

    // Check quota expiry (plan must be active to use remaining ads)
    // NULL expires_at means unlimited (admin / no expiry)
    if (!empty($quota['expires_at']) && strtotime($quota['expires_at']) < time()) {
        jsonError('Your ad plan has expired. Please purchase a new plan to continue posting.');
    }

    if ((int)$quota['ads_remaining'] <= 0) {
        jsonError('You have 0 ads remaining in your plan. Purchase a plan to post more ads.');
    }

    // ── Handle images: base64 data URLs → save to disk ───────────────
    $imageUrls = [];
    $rawImages = $b['images'] ?? [];
    if (is_string($rawImages)) {
        $rawImages = json_decode($rawImages, true) ?: [];
    }
    if (is_array($rawImages)) {
        $allowed = ['image/jpeg','image/png','image/webp','image/gif'];
        $maxBytes = MAX_UPLOAD_MB * 1024 * 1024;
        foreach (array_slice($rawImages, 0, 10) as $img) {
            if (!is_string($img)) continue;
            if (str_starts_with($img, 'data:image/')) {
                // Base64 data URL → decode and save
                if (preg_match('/^data:(image\/[a-z]+);base64,(.+)$/s', $img, $m)) {
                    $mime     = $m[1];
                    $decoded  = base64_decode($m[2], true);
                    if (!$decoded || strlen($decoded) > $maxBytes) continue;
                    if (!in_array($mime, $allowed)) continue;
                    $ext  = explode('/', $mime)[1];
                    $ext  = ($ext === 'jpeg') ? 'jpg' : $ext;
                    $name = 'lst_' . $uid . '_' . uniqid() . '.' . $ext;
                    $path = UPLOAD_DIR . $name;
                    if (file_put_contents($path, $decoded) !== false) {
                        $imageUrls[] = UPLOAD_URL . $name;
                    }
                }
            } elseif (str_starts_with($img, '/') || str_starts_with($img, 'http')) {
                if (filter_var($img, FILTER_VALIDATE_URL) || preg_match('/^\/uploads\/(listings\/)?lst_[0-9a-zA-Z_]+\.(jpg|jpeg|png|webp|gif)$/', $img)) {
                    $imageUrls[] = $img;
                }
            }
        }
    }

    // ── Insert listing ────────────────────────────────────────────
    $isCharity = ($b['price_type'] ?? '') === 'free' || ($category === 'Charity & Donations');
    $priceType = in_array($b['price_type'] ?? '', ['fixed','negotiable','free'])
               ? $b['price_type'] : 'fixed';
    $condition = in_array($b['condition'] ?? '', ['new','used','refurbished'])
               ? $b['condition'] : null;
    // Charity posts go to pending_review; others go active (unless admin has forced moderation)
    $status    = 'active';
    if ($isCharity) {
        $status = 'pending_review';
    } else {
        try {
            $autoApproveStmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'auto_approve_listings'");
            $autoApprove = $autoApproveStmt->fetchColumn();
            // Only hold for review if explicitly set to false/0
            if ($autoApprove === 'false' || $autoApprove === '0') {
                $status = 'pending_review';
            }
        } catch (Exception $e) {
            // If system_settings table doesn't exist or key missing, default to active
            $status = 'active';
        }
    }

    // --- FRAUD DETECTION HEURISTIC ---
    // If a car or electronics is listed for suspiciously low (under $10), flag for review
    $price = max(0, (float)($b['price'] ?? 0));
    $lcCategory = strtolower($category);
    if (($lcCategory === 'cars' || str_contains($lcCategory, 'electronic')) && $price < 10.00 && $priceType !== 'free') {
        $status = 'pending_review'; // Force review
    }


    $isAdmin = in_array($user['role'] ?? '', ['admin', 'super_admin']);
    if ($isAdmin) {
        $expires = null; // Admin/Founder seed listings do not expire
    } else {
        $expiresDays = $isCharity ? 12 : 30;  // Default
        if (!$isCharity) {
            $expiryStmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'listing_expiry_days'");
            $expiryVal = $expiryStmt ? $expiryStmt->fetchColumn() : false;
            if (is_numeric($expiryVal) && (int)$expiryVal > 0) {
                $expiresDays = (int)$expiryVal;
            }
        }
        $expires = date('Y-m-d H:i:s', strtotime("+{$expiresDays} days"));
    }
    $lat = isset($b['lat']) && $b['lat'] !== '' ? (float)$b['lat'] : null;
    $lng = isset($b['lng']) && $b['lng'] !== '' ? (float)$b['lng'] : null;
    $originalPrice = isset($b['original_price']) && $b['original_price'] !== '' ? (float)$b['original_price'] : null;

    $isStory = !empty($b['is_story']) ? 1 : 0;
    $videoUrl = clean($b['video_url'] ?? '');
    $isHighlight   = !empty($b['is_highlight']) ? 1 : 0;
    $isTop         = !empty($b['is_top']) ? 1 : 0;
    $hidePhone     = !empty($b['hide_phone']) ? 1 : 0;
    $allowWhatsapp = !empty($b['allow_whatsapp']) ? 1 : 0;
    $contactPhone  = clean($b['contact_phone'] ?? '');

    try {
        $db->prepare(
            'INSERT INTO listings
             (user_id, title, description, category, subcategory, price, original_price, price_type,
              location_city, location_state, location_area, lat, lng, is_story, video_url, is_highlight, is_top, hide_phone, allow_whatsapp, contact_phone, images, fields, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $uid,
            $title,
            clean($b['description'] ?? ''),
            $category,
            clean($b['subcategory'] ?? ''),
            max(0, (float)($b['price'] ?? 0)),
            $originalPrice,
            $priceType,
            clean($b['location_city']  ?? ''),
            clean($b['location_state'] ?? ''),
            clean($b['location_area']  ?? ''),
            $lat,
            $lng,
            $isStory,
            $videoUrl,
            $isHighlight,
            $isTop,
            $hidePhone,
            $allowWhatsapp,
            $contactPhone,
            json_encode($imageUrls),
            json_encode(is_string($b['fields'] ?? '') ? json_decode($b['fields'] ?? '{}', true) : ($b['fields'] ?? [])),
            $status,
            $expires,
        ]);
    } catch (PDOException $e) {
        jsonError('DB Error: ' . $e->getMessage(), 500);
    }
    $listingId = (int)$db->lastInsertId();

    // ── Deduct quota (charity posts don't use quota) ──────────────
    if (!$isCharity) {
        $db->prepare(
            'UPDATE user_quotas SET ads_remaining = ads_remaining - 1 WHERE user_id = ? AND ads_remaining > 0'
        )->execute([$uid]);
    }

    // Update user stats
    $db->exec("UPDATE users SET listing_count = listing_count + 1 WHERE id = $uid");

    // ─── TRIGGER NEIGHBORHOOD ALERTS ──────────────────────────────────────────
    if ($status === 'active') {
        try {
            // Find alerts matching category OR keyword
            $alertQuery = "SELECT a.*, u.fcm_token FROM search_alerts a JOIN users u ON u.id = a.user_id WHERE u.fcm_token IS NOT NULL AND u.fcm_token != '' AND a.user_id != ?";
            $alertParams = [$uid];
            $stmt = $db->prepare($alertQuery);
            $stmt->execute($alertParams);
            $alerts = $stmt->fetchAll();
            
            // Group tokens to avoid spamming the same user multiple times for the same listing
            $tokensToNotify = [];
            
            foreach ($alerts as $al) {
                $match = true;
                if ($al['category'] !== 'All' && strcasecmp($al['category'], $category) !== 0) $match = false;
                if ($match && !empty($al['keyword']) && stripos($title, $al['keyword']) === false && stripos($b['description'] ?? '', $al['keyword']) === false) $match = false;
                
                // Distance check if both alert and listing have geo coords
                if ($match && $lat && $lng && $al['lat'] && $al['lng']) {
                    $dist = 6371 * acos(cos(deg2rad($al['lat'])) * cos(deg2rad($lat)) * cos(deg2rad($lng) - deg2rad($al['lng'])) + sin(deg2rad($al['lat'])) * sin(deg2rad($lat)));
                    if ($dist > $al['radius']) $match = false;
                }
                
                if ($match) {
                    $tokensToNotify[$al['fcm_token']] = true;
                }
            }
            
            $tokens = array_keys($tokensToNotify);
            if (!empty($tokens)) {
                $serverKey = 'BBK_dVKcz9bNoAzAO8nwd552RmP1YKxLqOQ6gx6aXGjCoL5tSBDBvrg6qEKn87PmR0dhNVD26xKM_bFo2j-Rjko';
            }
        } catch(Exception $e) {}
    }

    jsonOk([
        'id'      => $listingId,
        'status'  => $status,
        'message' => ($status === 'pending_review') ? 'Listing submitted for review' : 'Listing published'
    ], 201);
}

// ─────────────────────────────────────────────────────────────────────
// UPDATE LISTING
// ─────────────────────────────────────────────────────────────────────
function updateListing(int $id): void {
    $user = requireAuth();
    $b    = getBody();
    $db   = getDB();

    // Check ownership (or admin)
    $stmt = $db->prepare('SELECT user_id, status, expires_at, images FROM listings WHERE id = ?');
    $stmt->execute([$id]);
    $listing = $stmt->fetch();
    if (!$listing) jsonError('Listing not found.', 404);
    if ((int)$listing['user_id'] !== (int)$user['id'] && !in_array($user['role'], ['admin','super_admin'])) {
        jsonError('You can only edit your own listings.', 403);
    }

    // ── Security: block re-activating an expired listing via status field ──
    // Only admins can force-reactivate; regular users must renew via renewal.php
    if (!in_array($user['role'], ['admin','super_admin'])) {
        $requestedStatus = $b['status'] ?? null;
        if ($requestedStatus === 'active') {
            $expiresAt = $listing['expires_at'] ? strtotime($listing['expires_at']) : 0;
            if ($expiresAt > 0 && $expiresAt < time()) {
                jsonError('This listing has expired. Please renew it to make it active again.', 403);
            }
        }
    }

    $uid = (int)$user['id'];

    // ── Process images: convert any base64 data URLs → disk files ──────
    $processedImages = null;
    $rawImagesUpdate = $b['images'] ?? null;
    if (is_string($rawImagesUpdate)) {
        $rawImagesUpdate = json_decode($rawImagesUpdate, true);
    }
    if ($rawImagesUpdate !== null && is_array($rawImagesUpdate)) {
        $allowed  = ['image/jpeg','image/png','image/webp','image/gif'];
        $maxBytes = MAX_UPLOAD_MB * 1024 * 1024;
        $processedImages = [];
        foreach (array_slice($rawImagesUpdate, 0, 10) as $img) {
            if (!is_string($img)) continue;
            if (str_starts_with($img, 'data:image/')) {
                // Base64 data URL → decode and save to disk
                if (preg_match('/^data:(image\/[a-z]+);base64,(.+)$/s', $img, $m)) {
                    $mime    = $m[1];
                    $decoded = base64_decode($m[2], true);
                    if (!$decoded || strlen($decoded) > $maxBytes) continue;
                    if (!in_array($mime, $allowed)) continue;
                    $ext  = explode('/', $mime)[1];
                    $ext  = ($ext === 'jpeg') ? 'jpg' : $ext;
                    $name = 'lst_' . $uid . '_' . uniqid() . '.' . $ext;
                    $path = UPLOAD_DIR . $name;
                    if (file_put_contents($path, $decoded) !== false) {
                        $processedImages[] = UPLOAD_URL . $name;
                    }
                }
            } elseif (str_starts_with($img, '/') || str_starts_with($img, 'http')) {
                // Ensure it's a valid URL, not a path traversal payload
                if (filter_var($img, FILTER_VALIDATE_URL) || preg_match('/^\/uploads\/(listings\/)?lst_[0-9a-zA-Z_]+\.(jpg|jpeg|png|webp|gif)$/', $img)) {
                    $processedImages[] = $img;
                }
            }
        }
        
        // Storage Bloat: Active delete old images when replacing them
        $oldImages = json_decode($listing['images'], true) ?: [];
        $oldBasenames = array_map('basename', $oldImages);
        $newBasenames = array_map('basename', $processedImages);
        
        $removedBasenames = array_diff($oldBasenames, $newBasenames);
        foreach ($removedBasenames as $filename) {
            if (!$filename) continue;
            $filepath = UPLOAD_DIR . $filename;
            // Additional check to prevent any accidental path traversal deletion
            if (file_exists($filepath) && strpos(realpath($filepath), realpath(UPLOAD_DIR)) === 0) {
                @unlink($filepath);
            }
        }
    }

    if (isset($b['title']) && trim($b['title']) === '') jsonError('Title cannot be empty.');
    if (isset($b['description']) && trim($b['description']) === '') jsonError('Description cannot be empty.');
    if (isset($b['category']) && trim($b['category']) === '') jsonError('Category cannot be empty.');
    if (isset($b['price']) && (float)$b['price'] < 0) jsonError('Price must be greater than or equal to 0.');

    // Build dynamic SET
    $allowed = ['title','description','category','subcategory','price','price_type',
                'location_city','location_state','location_area','lat','lng','images','fields','status','boosted',
                'is_story','video_url','is_highlight','is_top','hide_phone','allow_whatsapp','contact_phone'];
    $sets = []; $params = [];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $b)) continue;
        if ($field === 'images') {
            // Use the processed images array (base64 already converted to URLs)
            if ($processedImages !== null) {
                $sets[]   = "images = ?";
                $params[] = json_encode($processedImages);
            }
        } elseif ($field === 'fields') {
            $sets[]   = "fields = ?";
            $params[] = is_string($b[$field]) ? json_encode(json_decode($b[$field], true)) : json_encode($b[$field]);
        } else {
            $sets[]   = "{$field} = ?";
            $params[] = is_string($b[$field]) ? clean($b[$field]) : $b[$field];
        }
    }
    if (empty($sets)) jsonError('Nothing to update.');
    $params[] = $id;
    $db->prepare('UPDATE listings SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    
    // --- FRAUD DETECTION HEURISTIC ---
    $price = max(0, (float)($b['price'] ?? 0));
    $lcCategory = strtolower($b['category'] ?? $listing['category'] ?? '');
    if (($lcCategory === 'cars' || str_contains($lcCategory, 'electronic')) && $price < 10.00 && ($b['price_type'] ?? '') !== 'free') {
        $db->prepare("UPDATE listings SET status = 'pending_review' WHERE id = ?")->execute([$id]);
    }

    // --- PRICE DROP ALERT LOGIC ---
    if (isset($b['price'])) {
        $old_price = (float)($listing['price'] ?? 0);
        $new_price = (float)$b['price'];
        if ($old_price > 0 && $new_price < $old_price) {
            // Price dropped! Find users who favorited this
            $favStmt = $db->prepare("SELECT user_id FROM favorites WHERE listing_id = ?");
            $favStmt->execute([$id]);
            $favoriters = $favStmt->fetchAll(PDO::FETCH_COLUMN);
            
            if (!empty($favoriters)) {
                // Ensure table exists
                try {
                    $db->exec("
                        CREATE TABLE IF NOT EXISTS user_notifications (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            user_id INT NOT NULL,
                            type VARCHAR(50) NOT NULL,
                            title VARCHAR(255) NOT NULL,
                            message TEXT NOT NULL,
                            link VARCHAR(255),
                            is_read TINYINT(1) DEFAULT 0,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                        )
                    ");
                } catch (Exception $e) {}

                $title = $listing['title'] ?? 'A saved item';
                $msg = "Price Drop Alert: The price of {$title} dropped from Rs. " . number_format($old_price) . " to Rs. " . number_format($new_price) . "!";
                $notifStmt = $db->prepare("INSERT INTO user_notifications (user_id, type, title, message, link) VALUES (?, 'price_drop', 'Price Drop!', ?, ?)");
                foreach ($favoriters as $uid_fav) {
                    try {
                        $notifStmt->execute([$uid_fav, $msg, "Listing Detail.html?id={$id}"]);
                    } catch (Exception $e) {}
                }
            }
        }
    }
    
    $fetchUpdated = $db->prepare(
        'SELECT l.*, u.id AS seller_id, u.name AS seller_name, u.email AS seller_email,
                u.phone AS seller_phone, u.avatar AS seller_avatar,
                u.city AS seller_city, u.state AS seller_state,
                u.created_at AS seller_since, u.is_verified AS seller_is_verified, u.trusted_seller AS seller_trusted
         FROM listings l
         JOIN users u ON u.id = l.user_id
         WHERE l.id = ?'
    );
    $fetchUpdated->execute([$id]);
    $updatedRow = $fetchUpdated->fetch();
    if ($updatedRow) {
        $updatedRow['id']               = (int)$updatedRow['id'];
        $updatedRow['user_id']          = (int)$updatedRow['user_id'];
        $updatedRow['price']            = (float)$updatedRow['price'];
        if ($updatedRow['original_price'] !== null) $updatedRow['original_price'] = (float)$updatedRow['original_price'];
        $updatedRow['images']           = normalizeImagesArray($updatedRow['images'] ?? []);
        $updatedRow['thumbnail']        = $updatedRow['images'][0] ?? null;
        $updatedRow['seller_avatar']    = toAbsoluteUrl($updatedRow['seller_avatar'] ?? null);
        $updatedRow['seller_is_verified']= (bool)$updatedRow['seller_is_verified'];
        $updatedRow['seller_trusted']   = (bool)$updatedRow['seller_trusted'];
        $updatedRow['message']          = 'Listing updated.';
        jsonOk($updatedRow);
    }

    jsonOk(['message' => 'Listing updated.']);
}


// ─────────────────────────────────────────────────────────────────────
// DELETE LISTING
// ─────────────────────────────────────────────────────────────────────
function deleteListing(int $id): void {
    $user = requireAuth();
    $db   = getDB();
    $stmt = $db->prepare('SELECT user_id, images FROM listings WHERE id = ?');
    $stmt->execute([$id]);
    $listing = $stmt->fetch();
    if (!$listing) jsonError('Listing not found.', 404);
    if ((int)$listing['user_id'] !== (int)$user['id'] && !in_array($user['role'], ['admin','super_admin'])) {
        jsonError('You can only delete your own listings.', 403);
    }
    // Delete images from disk
    $images = json_decode($listing['images'] ?? '[]', true) ?: [];
    foreach ($images as $imgPath) {
        $filename = basename($imgPath);
        $full = UPLOAD_DIR . $filename;
        if (file_exists($full) && strpos(realpath($full), realpath(UPLOAD_DIR)) === 0) {
            @unlink($full);
        }
    }
    $db->prepare('DELETE FROM listings WHERE id = ?')->execute([$id]);
    jsonOk(['message' => 'Listing deleted.']);
}

// SIMILAR TITLES (for AI-style suggestions on Post Listing)
function getSimilarTitles(): void {
    $q        = clean($_GET['q'] ?? '');
    $category = clean($_GET['category'] ?? '');
    if (strlen($q) < 3) { jsonOk(['titles' => []]); return; }

    $db = getDB();
    $where = ["l.status = 'active'", "l.title LIKE :q"];
    $params = [':q' => '%' . $q . '%'];

    if ($category) {
        $where[] = 'l.category = :cat';
        $params[':cat'] = $category;
    }

    $sql = 'SELECT DISTINCT l.title, l.price, l.category FROM listings l WHERE ' . implode(' AND ', $where) . ' ORDER BY l.views DESC LIMIT 6';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonOk(['titles' => $rows]);
}

// ─────────────────────────────────────────────────────────────────────
// GET STATS — public endpoint for Landing Page hero counters
// GET /api/listings.php?action=stats
// Returns: total_active, total_listings, total_sellers, total_users
// ─────────────────────────────────────────────────────────────────────
function getStats(): void {
    $db = getDB();

    // Total active listings (not expired)
    $activeStmt = $db->query(
        "SELECT COUNT(*) FROM listings
         WHERE status = 'active' AND (expires_at IS NULL OR expires_at > NOW())"
    );
    $totalActive = (int)$activeStmt->fetchColumn();

    // Total listings ever posted
    $totalListings = (int)$db->query('SELECT COUNT(*) FROM listings')->fetchColumn();

    // Total unique sellers (users who posted at least 1 listing)
    $totalSellers = (int)$db->query('SELECT COUNT(DISTINCT user_id) FROM listings')->fetchColumn();

    // Total registered active users
    $totalUsers = (int)$db->query('SELECT COUNT(*) FROM users WHERE is_active = 1')->fetchColumn();

    jsonOk([
        'total_active'   => $totalActive,
        'total_listings' => $totalListings,
        'total_sellers'  => $totalSellers,
        'total_users'    => $totalUsers,
    ]);
}

