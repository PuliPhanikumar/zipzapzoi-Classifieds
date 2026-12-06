<?php
/**
 * ZipZapZoi Classifieds — Boost API
 *
 * POST /api/boost.php
 *   Body: { listing_id, boost_days, razorpay_payment_id, razorpay_order_id, razorpay_signature }
 *
 * Boost Pricing (server-enforced):
 *   1 day  → ₹29
 *   7 days → ₹149
 *  30 days → ₹399
 *
 * Server-enforced rules:
 *  1. User must own the listing
 *  2. Listing must be active and not expired
 *  3. Payment signature verified via HMAC-SHA256
 *  4. Payment amount verified via Razorpay API
 *  5. Replay protection: payment_id must be unique
 *  6. Extends boosted_until if already boosted (stacks correctly)
 */
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

$user = requireAuth();
$b    = getBody();

$listingId      = (int)($b['listing_id']          ?? 0);
$boostDays      = (int)($b['boost_days']           ?? 0);
$useBoostCredit = !empty($b['use_boost_credit']);
$paymentId      = clean($b['razorpay_payment_id'] ?? '');
$orderId        = clean($b['razorpay_order_id']   ?? '');
$signature      = clean($b['razorpay_signature']  ?? '');

if (!$listingId)  jsonError('listing_id is required.');
if ($useBoostCredit && !$boostDays) $boostDays = 7;
if (!in_array($boostDays, [1, 7, 30])) jsonError('Invalid boost duration. Choose 1, 7, or 30 days.');
if (!$useBoostCredit && (!$paymentId || !$orderId || !$signature)) jsonError('Payment details are incomplete.');

$db = getDB();

// Server-side price table (reads admin featured_prices if configured, else defaults)
$pricingTable = [1 => 29, 7 => 149, 30 => 399];
try {
    $fpRaw = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'featured_prices'")->fetchColumn();
    if ($fpRaw) {
        $fp = json_decode($fpRaw, true);
        if (is_array($fp)) {
            if (!empty($fp['feat1d']) && (float)$fp['feat1d'] > 0)   $pricingTable[1]  = (float)$fp['feat1d'];
            if (!empty($fp['feat7d']) && (float)$fp['feat7d'] > 0)   $pricingTable[7]  = (float)$fp['feat7d'];
            if (!empty($fp['feat30d']) && (float)$fp['feat30d'] > 0) $pricingTable[30] = (float)$fp['feat30d'];
        }
    }
} catch (\Throwable $e) {}
$expectedAmount = $pricingTable[$boostDays];

// ── 1. Fetch the listing ──────────────────────────────────────────
$stmt = $db->prepare(
    'SELECT id, user_id, title, status, expires_at, boosted, boosted_until FROM listings WHERE id = ?'
);
$stmt->execute([$listingId]);
$listing = $stmt->fetch();
if (!$listing) jsonError('Listing not found.', 404);

// ── 2. Ownership check ────────────────────────────────────────────
if ((int)$listing['user_id'] !== (int)$user['id']) {
    jsonError('You can only boost your own listings.', 403);
}

// ── 3. Listing must be active and not expired ─────────────────────
if ($listing['status'] !== 'active') {
    jsonError("Only active listings can be boosted. Current status: {$listing['status']}.");
}
$expiresAt = $listing['expires_at'] ? strtotime($listing['expires_at']) : 0;
if ($expiresAt > 0 && $expiresAt < time()) {
    jsonError('This listing has expired. Renew it first before boosting.');
}

$usedCredit = false;
if ($useBoostCredit) {
    $boostDays = 7; // 1 boost credit = 7-day featured boost
    $qStmt = $db->prepare("SELECT plan_id, IFNULL(boost_credits, 0) AS boost_credits, expires_at FROM user_quotas WHERE user_id = ?");
    $qStmt->execute([$user['id']]);
    $qRow = $qStmt->fetch();
    $notExpired = $qRow && (empty($qRow['expires_at']) || strtotime($qRow['expires_at']) > time());
    $isPro = $qRow && $qRow['plan_id'] === 'pro' && $notExpired;
    $credits = $qRow ? (int)$qRow['boost_credits'] : 0;

    if ($isPro) {
        $usedCredit = true;
    } elseif ($credits > 0 && $notExpired) {
        $db->prepare("UPDATE user_quotas SET boost_credits = GREATEST(0, boost_credits - 1) WHERE user_id = ? AND boost_credits > 0")->execute([$user['id']]);
        $usedCredit = true;
    } else {
        jsonError('No boost credits remaining. Please pay via Razorpay or upgrade your plan.', 402);
    }
    $expectedAmount = 0;
    $paymentId = 'CREDIT-BOOST-' . $user['id'] . '-' . time();
    $orderId   = 'CREDIT';
} else {
    // ── 4. Verify Razorpay signature ──────────────────────────────────
    if (!verifyRazorpaySignature($orderId, $paymentId, $signature)) {
        error_log("Boost sig mismatch: listing={$listingId} user={$user['id']} payment={$paymentId}");
        jsonError('Payment verification failed. Please contact support.', 422);
    }

    // ── 5. Replay protection ──────────────────────────────────────────
    $dup = $db->prepare('SELECT id FROM transactions WHERE razorpay_payment_id = ?');
    $dup->execute([$paymentId]);
    if ($dup->fetch()) {
        error_log("Boost replay: listing={$listingId} payment={$paymentId}");
        jsonError('This payment has already been used.', 409);
    }

    // ── 6. Verify amount via Razorpay API ─────────────────────────────
    $expectedPaise = (int)round($expectedAmount * 100);
    $keys   = getRazorpayKeys();
    $keyId  = $keys['razorpay_key']    ?? '';
    $secret = $keys['razorpay_secret'] ?? '';

    if ($keyId && $secret) {
        $ch = curl_init("https://api.razorpay.com/v1/payments/{$paymentId}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => "$keyId:$secret",
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 10,
        ]);
        $rpBody = curl_exec($ch);
        $rpErr  = curl_error($ch);
        curl_close($ch);

        if ($rpErr) {
            error_log("Boost Razorpay API error: $rpErr");
            jsonError('Could not verify payment with Razorpay. Please try again.');
        }

        $rp = json_decode($rpBody, true);
        if (!$rp || !in_array($rp['status'] ?? '', ['captured', 'authorized'])) {
            jsonError('Payment has not been captured yet. Complete payment first.');
        }
        if ((int)($rp['amount'] ?? 0) < $expectedPaise) {
            error_log("Boost underpayment: paid={$rp['amount']} expected={$expectedPaise} listing={$listingId}");
            jsonError("Incorrect boost payment. Expected ₹{$expectedAmount} for {$boostDays}-day boost.", 422);
        }
    } else {
        error_log("ZZZ Boost: Razorpay keys not set. Proceeding without amount verify. Listing:{$listingId}");
    }
}

// ── 7. All checks passed — apply boost ───────────────────────────
// If already boosted and still active, extend from current boosted_until
// Otherwise start fresh from NOW()
$baseTime = 'NOW()';
if ($listing['boosted'] && $listing['boosted_until'] && strtotime($listing['boosted_until']) > time()) {
    $baseTime = "'" . $listing['boosted_until'] . "'";
}
$newBoostUntil = date('Y-m-d H:i:s', strtotime("+{$boostDays} days", $listing['boosted_until'] && strtotime($listing['boosted_until']) > time() ? strtotime($listing['boosted_until']) : time()));

$db->prepare(
    "UPDATE listings
     SET boosted       = 1,
         boosted_until = ?,
         updated_at    = NOW()
     WHERE id = ?"
)->execute([$newBoostUntil, $listingId]);

// ── 8. Record the boost transaction ──────────────────────────────
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS transactions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            plan_id VARCHAR(50),
            plan_name VARCHAR(255),
            amount DECIMAL(10,2) NOT NULL,
            razorpay_payment_id VARCHAR(255),
            razorpay_order_id VARCHAR(255),
            status VARCHAR(50) DEFAULT 'pending',
            payment_method VARCHAR(50) DEFAULT 'razorpay',
            promo_code VARCHAR(50) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user (user_id)
        )
    ");
    // Add missing columns if table already exists
    try { $db->exec("ALTER TABLE transactions ADD COLUMN payment_method VARCHAR(50) DEFAULT 'razorpay'"); } catch(Exception $e) {}
    try { $db->exec("ALTER TABLE transactions ADD COLUMN promo_code VARCHAR(50) DEFAULT NULL"); } catch(Exception $e) {}
} catch(Exception $e) {}

$db->prepare(
    'INSERT INTO transactions
     (user_id, plan_id, plan_name, amount, razorpay_payment_id, razorpay_order_id, status, payment_method)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    (int)$user['id'],
    "boost_{$boostDays}d",
    $usedCredit ? "Ad Boost (7 Days) — Plan Credit" : "Ad Boost ({$boostDays} Day" . ($boostDays > 1 ? 's' : '') . ") — ₹{$expectedAmount}",
    $expectedAmount,
    $paymentId,
    $orderId,
    'success',
    $usedCredit ? 'boost_credit' : 'razorpay',
]);

jsonOk([
    'message'      => "⚡ Your listing is now Boosted for {$boostDays} day" . ($boostDays > 1 ? 's' : '') . "! It will appear at the top of search results.",
    'listing_id'   => $listingId,
    'boosted_until' => $newBoostUntil,
    'boost_days'   => $boostDays,
    'amount_paid'  => $expectedAmount,
]);
