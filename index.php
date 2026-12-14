<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';

$pdo = null;
$databaseError = null;
try {
    $pdo = db();
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    $databaseError = 'The database is not available. Import database/schema.sql and check config.php.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'login' && $pdo) {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $stmt = $pdo->prepare(
            'SELECT user_id, full_name, email, password_hash, role
             FROM users WHERE email = ? LIMIT 1'
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (
            $user
            && in_array($user['role'], ['staff', 'rider'], true)
            && password_verify($password, $user['password_hash'])
        ) {
            session_regenerate_id(true);
            unset($user['password_hash']);
            $_SESSION['user'] = $user;
            flash('Welcome back, ' . $user['full_name'] . '.');
            redirect('index.php');
        }

        flash('Email or password is incorrect.', 'error');
    } elseif ($action === 'register' && $pdo) {
        $name = trim((string) ($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            flash('Enter your name, a valid email, and a password with at least 8 characters.', 'error');
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare(
                    'INSERT INTO users (full_name, email, password_hash, role)
                     VALUES (?, ?, ?, "rider")'
                );
                $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                $userId = (int) $pdo->lastInsertId();
                $riderId = 'R-' . str_pad((string) $userId, 6, '0', STR_PAD_LEFT);
                $riderStmt = $pdo->prepare('UPDATE users SET rider_id = ? WHERE user_id = ?');
                $riderStmt->execute([$riderId, $userId]);
                $pdo->commit();
                flash('Rider account created. You can now sign in.');
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ((string) $exception->getCode() === '23000') {
                    flash('That email address is already registered.', 'error');
                } else {
                    error_log($exception->getMessage());
                    flash('Registration could not be completed. Please try again.', 'error');
                }
            }
        }
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        flash('You have been signed out.');
        redirect('index.php');
    } elseif ($action === 'create_shipment' && $pdo) {
        $staff = require_role('staff');
        $senderName = trim((string) ($_POST['sender_name'] ?? ''));
        $recipientName = trim((string) ($_POST['recipient_name'] ?? ''));
        $city = trim((string) ($_POST['recipient_city'] ?? ''));
        $address = trim((string) ($_POST['recipient_address'] ?? ''));
        $riderId = trim((string) ($_POST['rider_id'] ?? ''));
        $weights = array_map('trim', explode(',', (string) ($_POST['weights'] ?? '')));

        $validParcels = count($weights) > 0;
        foreach ($weights as $weight) {
            $validParcels = $validParcels && $weight !== '' && is_numeric($weight) && (float) $weight > 0;
        }

        if ($senderName === '' || strlen($senderName) > 480 || $recipientName === '' || $city === '' || $address === '' || !$validParcels) {
            flash('Complete shipment details and enter one positive weight for each parcel.', 'error');
        } else {
            try {
                $pdo->beginTransaction();
                $trackingNo = 'TRK-' . strtoupper(bin2hex(random_bytes(8)));
                $senderId = 'S-' . strtoupper(bin2hex(random_bytes(6)));
                $senderStmt = $pdo->prepare(
                    'INSERT INTO senders (sender_id, user_id, sender_name) VALUES (?, NULL, ?)'
                );
                $senderStmt->execute([$senderId, $senderName]);

                $recipientStmt = $pdo->prepare(
                    'INSERT INTO recipients (recipient_name, city, address) VALUES (?, ?, ?)'
                );
                $recipientStmt->execute([$recipientName, $city, $address]);
                $recipientId = (int) $pdo->lastInsertId();

                $shipmentStmt = $pdo->prepare(
                    'INSERT INTO shipments (tracking_no, sender_id, recipient_id, rider_id, created_by)
                     VALUES (?, ?, ?, NULLIF(?, ""), ?)'
                );
                $shipmentStmt->execute([$trackingNo, $senderId, $recipientId, $riderId, $staff['user_id']]);

                $parcelStmt = $pdo->prepare(
                    'INSERT INTO parcels (parcel_id, tracking_no, weight_kg) VALUES (?, ?, ?)'
                );
                $generatedParcelIds = [];
                foreach ($weights as $index => $weight) {
                    $parcelId = 'P-' . substr($trackingNo, -6) . '-' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                    $parcelStmt->execute([$parcelId, $trackingNo, (float) $weight]);
                    $generatedParcelIds[] = $parcelId;
                }

                $eventStmt = $pdo->prepare(
                    'INSERT INTO tracking_events (tracking_no, event_time, location, status, notes, created_by)
                     VALUES (?, NOW(), ?, "Accepted", ?, ?)'
                );
                $eventStmt->execute([$trackingNo, 'Origin Hub', 'Shipment registered', $staff['user_id']]);
                $pdo->commit();
                flash('Shipment ' . $trackingNo . ' was created. Parcel IDs: ' . implode(', ', $generatedParcelIds));
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($exception->getMessage());
                flash('Shipment could not be created. Check the sender, rider, and parcel weights.', 'error');
            }
        }
        redirect('index.php');
    } elseif ($action === 'add_event' && $pdo) {
        $staff = require_role('staff');
        $trackingNo = trim((string) ($_POST['tracking_no'] ?? ''));
        $location = trim((string) ($_POST['location'] ?? ''));
        $status = (string) ($_POST['status'] ?? '');
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $eventInput = (string) ($_POST['event_time'] ?? '');
        $eventTime = DateTime::createFromFormat('Y-m-d\TH:i', $eventInput);
        $validStatuses = ['Accepted', 'In transit', 'At branch', 'Out for delivery', 'Delivered', 'Exception'];

        if ($trackingNo === '' || $location === '' || !in_array($status, $validStatuses, true)
            || !$eventTime || $eventTime->format('Y-m-d\TH:i') !== $eventInput) {
            flash('Enter a valid event time, location, and status.', 'error');
        } else {
            try {
                $pdo->beginTransaction();
                $eventStmt = $pdo->prepare(
                    'CALL sp_add_tracking_event(?, ?, ?, ?, ?, ?)'
                );
                $eventStmt->execute([
                    $trackingNo,
                    $eventTime->format('Y-m-d H:i:s'),
                    $location,
                    $status,
                    $notes,
                    $staff['user_id'],
                ]);
                $pdo->commit();
                flash('Tracking event added to ' . $trackingNo . '.');
            } catch (RuntimeException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                flash($exception->getMessage(), 'error');
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $exception->errorInfo[2] ?? $exception->getMessage();
                flash($message, 'error');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($exception->getMessage());
                flash('The tracking event could not be saved.', 'error');
            }
        }
        redirect('index.php?shipment=' . rawurlencode($trackingNo));
    } elseif ($action === 'delete_shipment' && $pdo) {
        require_role('staff');
        $trackingNo = trim((string) ($_POST['tracking_no'] ?? ''));

        if ($trackingNo === '') {
            flash('A tracking number is required to delete a shipment.', 'error');
        } else {
            try {
                $pdo->beginTransaction();
                $deleteStmt = $pdo->prepare('CALL sp_delete_delivered_shipment(?)');
                $deleteStmt->execute([$trackingNo]);
                $pdo->commit();
                flash('Delivered shipment ' . $trackingNo . ' was deleted.');
            } catch (RuntimeException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                flash($exception->getMessage(), 'error');
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $exception->errorInfo[2] ?? $exception->getMessage();
                flash($message, 'error');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($exception->getMessage());
                flash('The delivered shipment could not be deleted.', 'error');
            }
        }
        redirect('index.php');
    }
}

$user = current_user();
if ($user && !in_array($user['role'], ['staff', 'rider'], true)) {
    unset($_SESSION['user']);
    $user = null;
}

$flashMessage = take_flash();
$shipment = null;
$shipmentNotFound = false;
$shipmentQuery = trim((string) ($_GET['shipment'] ?? ''));
$publicTrackQuery = trim((string) ($_GET['track'] ?? ''));
$publicShipment = null;
$publicShipmentNotFound = false;

if ($pdo && $user && $shipmentQuery !== '') {
    $shipment = shipment_for_user($pdo, $shipmentQuery, $user);
    $shipmentNotFound = !$shipment;
}

if ($pdo && !$user && $publicTrackQuery !== '') {
    $publicShipment = shipment_for_tracking_number($pdo, $publicTrackQuery);
    $publicShipmentNotFound = !$publicShipment;
}

$shipments = [];
$riders = [];
$stats = ['total' => 0, 'transit' => 0, 'delivered' => 0, 'exception' => 0];

if ($pdo && $user && $user['role'] === 'staff' && !$shipmentQuery) {
    $shipments = $pdo->query(
        'SELECT sh.tracking_no, se.sender_name, re.recipient_name, re.city,
                ri.full_name AS rider_name, ev.status, ev.location, ev.event_time
         FROM shipments sh
         JOIN senders se ON se.sender_id = sh.sender_id
         JOIN recipients re ON re.recipient_id = sh.recipient_id
         LEFT JOIN users ri ON ri.rider_id = sh.rider_id AND ri.role = "rider"
         LEFT JOIN tracking_events ev ON ev.event_id = (
             SELECT ev2.event_id FROM tracking_events ev2
             WHERE ev2.tracking_no = sh.tracking_no
             ORDER BY ev2.event_time DESC, ev2.event_id DESC LIMIT 1
         )
         ORDER BY sh.created_at DESC'
    )->fetchAll();
    $riders = $pdo->query(
        'SELECT rider_id, full_name AS rider_name
         FROM users
         WHERE role = "rider" AND active = 1 AND rider_id IS NOT NULL
         ORDER BY full_name'
    )->fetchAll();
    $stats['total'] = count($shipments);
    foreach ($shipments as $row) {
        if (in_array($row['status'], ['In transit', 'At branch', 'Out for delivery'], true)) {
            $stats['transit']++;
        } elseif ($row['status'] === 'Delivered') {
            $stats['delivered']++;
        } elseif ($row['status'] === 'Exception') {
            $stats['exception']++;
        }
    }
} elseif ($pdo && $user && $user['role'] === 'rider' && !$shipmentQuery) {
    $stmt = $pdo->prepare(
    'SELECT sh.tracking_no, se.sender_name, re.recipient_name, re.city,
            ev.status, ev.location, ev.event_time
     FROM users ri
     JOIN shipments sh ON sh.rider_id = ri.rider_id
     JOIN senders se ON se.sender_id = sh.sender_id
     JOIN recipients re ON re.recipient_id = sh.recipient_id
     LEFT JOIN tracking_events ev ON ev.event_id = (
         SELECT ev2.event_id FROM tracking_events ev2
         WHERE ev2.tracking_no = sh.tracking_no
         ORDER BY ev2.event_time DESC, ev2.event_id DESC LIMIT 1
     )
     WHERE ri.user_id = ?
       AND ri.role = "rider"
       AND ri.active = 1
       AND (ev.status IS NULL OR ev.status <> "Delivered")
     ORDER BY sh.created_at DESC'
);
    $stmt->execute([$user['user_id']]);
    $shipments = $stmt->fetchAll();
}

$pageTitle = $shipment
    ? $shipment['tracking_no']
    : ($publicShipment ? $publicShipment['tracking_no'] : ($user ? 'Dashboard' : 'ParcelFlow'));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> · Delivery Tracking</title>
    <link rel="stylesheet" href="assets/style.css?v=18">
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php"><img class="brand-logo" src="assets/parceltrack-logo.jpg" alt="ParcelTrack — track every parcel, every step"></a>
    <?php if ($user): ?>
        <div class="topbar-user">
            <span class="user-chip"><?= $user['role'] === 'staff' ? 'Admin' : e(ucfirst($user['role'])) ?></span>
            <span class="user-name"><?= e($user['full_name']) ?></span>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="logout">
                <button class="link-button" type="submit">Sign out</button>
            </form>
        </div>
    <?php endif; ?>
</header>

<main class="shell">
    <?php if ($flashMessage): ?>
        <div class="notice <?= e($flashMessage['type']) ?>"><?= e($flashMessage['message']) ?></div>
    <?php endif; ?>
    <?php if ($databaseError): ?>
        <div class="notice error"><?= e($databaseError) ?></div>
    <?php endif; ?>

    <?php if (!$user && $publicTrackQuery === ''): ?>
        <section class="auth-layout">
            <div class="hero-panel">
                <img class="hero-visual" src="assets/parcel-orbit.svg" alt="" aria-hidden="true">
                <h1>Track your<br>parcel delivery</h1>
                <p>Welcome! Sign in as a rider to view assigned deliveries, recipient details, and the latest shipment updates.</p>
                <div class="hero-route">
                    <span class="route-node active"><span></span> Accepted</span>
                    <span class="route-dash"></span>
                    <span class="route-node"><span></span> In transit</span>
                    <span class="route-dash"></span>
                    <span class="route-node"><span></span> Delivered</span>
                </div>
                <div class="hero-foot">REGIONAL COURIER COMPANY</div>
            </div>
            <div class="auth-column">
                <section class="card tracker-card">
                    <div class="card-overline">TRACK MY PARCEL</div>
                    <h2>Enter your tracking number</h2>
                    <form method="get" class="form-stack tracker-form">
                        <div class="tracker-inline">
                            <input type="text" name="track" placeholder="e.g. TRK-101" value="<?= e($publicTrackQuery) ?>" required>
                            <button class="button primary" type="submit">Track</button>
                        </div>
                    </form>
                    <p class="muted">Use the shipment code to see the current status and scan history.</p>
                </section>
                <section class="card auth-card login-card">
                    <h2>Sign in</h2>
                    <form method="post" class="form-stack">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="login">
                        <label>Email address<input name="email" type="email" autocomplete="username" required></label>
                        <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
                        <button class="button primary full" type="submit">Sign in <span aria-hidden="true">→</span></button>
                    </form>
                </section>
                <details class="card register-card">
                    <summary><span>Create account</span></summary>
                    <form method="post" class="form-stack register-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="register">
                        <label>Full name<input name="full_name" autocomplete="name" required></label>
                        <label>Email address<input name="email" type="email" autocomplete="email" required></label>
                        <label>Password <small>At least 8 characters</small><input name="password" type="password" minlength="8" autocomplete="new-password" required></label>
                        <button class="button secondary full" type="submit">Create account</button>
                    </form>
                </details>
            </div>
        </section>
        <section class="project-brief">
            <div class="project-intro card">
                <div class="card-overline">YOUR ASSIGNED PROJECT</div>
                <h2>Parcel Delivery and Shipment Tracking</h2>
                <div class="project-setting">REGIONAL COURIER COMPANY</div>
                <p>A courier handles parcels between branches. Each shipment’s sender, recipient, assigned rider, and scanning history are placed in one row, obscuring the sequence of delivery events.</p>
            </div>
            <section class="card rules-card">
                <div class="card-overline">BUSINESS RULES</div>
                <ol class="rules-list">
                    <li>Every shipment has a unique tracking number and a sender and recipient.</li>
                    <li>One shipment may include several parcels; each parcel has a declared weight.</li>
                    <li>Shipments can have multiple time-stamped tracking events, recorded in chronological order.</li>
                    <li>Each tracking event has a location and status; the newest event determines displayed shipment progress.</li>
                    <li>An assigned rider may handle many shipments, but delivery confirmation requires a final Delivered event.</li>
                </ol>
            </section>
        </section>
    <?php elseif (!$user && $publicTrackQuery !== ''): ?>
        <a class="back-link" href="index.php">← Back to tracker</a>
        <?php if ($publicShipmentNotFound): ?>
            <section class="empty-state card"><span class="empty-icon">?</span><h2>We couldn’t find that tracking number</h2><p>Double-check the code and try again, or sign in to view your full account-linked shipment list.</p></section>
        <?php else: ?>
            <section class="detail-heading">
                <div><div class="card-overline">TRACKING STATUS</div><h1><?= e($publicShipment['tracking_no']) ?></h1></div>
                <?php if ($publicShipment['latest_event']): ?>
                    <span class="status-pill <?= e(status_class($publicShipment['latest_event']['status'])) ?>"><?= e($publicShipment['latest_event']['status']) ?></span>
                <?php endif; ?>
            </section>
            <?php $latestPublicStatus = $publicShipment['latest_event']['status'] ?? 'Accepted'; $latestPublicLocation = $publicShipment['latest_event']['location'] ?? 'Awaiting first scan'; ?>
            <section class="status-banner status-banner--<?= e(status_class($latestPublicStatus)) ?>">
                <div>
                    <div class="card-overline">CURRENT STATUS</div>
                    <h2><?= e($latestPublicStatus) ?></h2>
                </div>
                <div class="status-banner__meta">
                    <span>Last update: <?= e(format_datetime($publicShipment['latest_event']['event_time'] ?? null)) ?></span>
                    <span>At: <?= e($latestPublicLocation) ?></span>
                </div>
            </section>
            <div class="detail-grid">
                <section class="card detail-card">
                    <div class="section-title"><h2>Delivery overview</h2><span class="muted">Latest update: <?= e($publicShipment['latest_event'] ? format_datetime($publicShipment['latest_event']['event_time']) : 'No event yet') ?></span></div>
                    <div class="route-overview">
                        <div class="route-stop"><span class="stop-dot origin"></span><div><small>FROM</small><strong>Regional Courier</strong></div></div>
                        <div class="route-connector"></div>
                        <div class="route-stop"><span class="stop-dot destination"></span><div><small>DELIVER TO</small><strong><?= e($publicShipment['recipient_name']) ?></strong><span><?= e($publicShipment['recipient_city']) ?><?= $publicShipment['recipient_address'] ? ' · ' . e($publicShipment['recipient_address']) : '' ?></span></div></div>
                    </div>
                    <div class="detail-meta"><div><small>ASSIGNED RIDER</small><strong><?= e($publicShipment['rider_name'] ?: 'Not assigned') ?></strong></div><div><small>PARCELS</small><strong><?= count($publicShipment['parcels']) ?> parcel<?= count($publicShipment['parcels']) === 1 ? '' : 's' ?></strong></div></div>
                    <div class="parcel-list">
                        <?php foreach ($publicShipment['parcels'] as $parcel): ?>
                            <div class="parcel-row"><span><?= e($parcel['parcel_id']) ?></span><strong><?= e(number_format((float) $parcel['weight_kg'], 2)) ?> kg</strong></div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <section class="card timeline-card">
                    <div class="section-title"><h2>Tracking history</h2><span class="muted"><?= count($publicShipment['events']) ?> scans</span></div>
                    <?php if ($publicShipment['events']): ?>
                        <ol class="timeline">
                            <?php foreach ($publicShipment['events'] as $event): ?>
                                <li><span class="timeline-dot <?= e(status_class($event['status'])) ?>"></span><div class="timeline-content"><div class="timeline-top"><strong><?= e($event['status']) ?></strong><time><?= e(format_datetime($event['event_time'])) ?></time></div><span><?= e($event['location']) ?></span><?php if ($event['notes']): ?><p><?= e($event['notes']) ?></p><?php endif; ?></div></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php else: ?>
                        <p class="muted">No tracking events yet.</p>
                    <?php endif; ?>
                </section>
            </div>
        <?php endif; ?>
    <?php elseif ($shipmentQuery !== ''): ?>
        <a class="back-link" href="index.php">← Back to dashboard</a>
        <?php if ($shipmentNotFound): ?>
            <section class="empty-state card"><span class="empty-icon">?</span><h2>We couldn’t find that shipment</h2><p>Check the tracking number or go back to your dashboard to see your shipments.</p></section>
        <?php else: ?>
            <section class="detail-heading">
                <div><div class="card-overline">SHIPMENT DETAILS</div><h1><?= e($shipment['tracking_no']) ?></h1></div>
                <?php if ($shipment['latest_event']): ?>
                    <span class="status-pill <?= e(status_class($shipment['latest_event']['status'])) ?>"><?= e($shipment['latest_event']['status']) ?></span>
                <?php endif; ?>
            </section>
            <?php $latestStatus = $shipment['latest_event']['status'] ?? 'Accepted'; $latestLocation = $shipment['latest_event']['location'] ?? 'Awaiting first scan'; ?>
            <section class="status-banner status-banner--<?= e(status_class($latestStatus)) ?>">
                <div>
                    <div class="card-overline">CURRENT STATUS</div>
                    <h2><?= e($latestStatus) ?></h2>
                </div>
                <div class="status-banner__meta">
                    <span>Last update: <?= e(format_datetime($shipment['latest_event']['event_time'] ?? null)) ?></span>
                    <span>At: <?= e($latestLocation) ?></span>
                </div>
            </section>
            <div class="detail-grid">
                <section class="card detail-card">
                    <div class="section-title"><h2>Delivery overview</h2><span class="muted">Created <?= e(format_datetime($shipment['created_at'])) ?></span></div>
                    <div class="route-overview">
                        <div class="route-stop"><span class="stop-dot origin"></span><div><small>FROM</small><strong><?= e($shipment['sender_name']) ?></strong></div></div>
                        <div class="route-connector"></div>
                        <div class="route-stop"><span class="stop-dot destination"></span><div><small>DELIVER TO</small><strong><?= e($shipment['recipient_name']) ?></strong><span><?= e($shipment['recipient_city']) ?><?= $shipment['recipient_address'] ? ' · ' . e($shipment['recipient_address']) : '' ?></span></div></div>
                    </div>
                    <div class="detail-meta"><div><small>ASSIGNED RIDER</small><strong><?= e($shipment['rider_name'] ?: 'Not assigned') ?></strong></div><div><small>PARCELS</small><strong><?= count($shipment['parcels']) ?> parcel<?= count($shipment['parcels']) === 1 ? '' : 's' ?></strong></div></div>
                    <div class="parcel-list">
                        <?php foreach ($shipment['parcels'] as $parcel): ?>
                            <div class="parcel-row"><span><?= e($parcel['parcel_id']) ?></span><strong><?= e(number_format((float) $parcel['weight_kg'], 2)) ?> kg</strong></div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <section class="card timeline-card">
                    <div class="section-title"><h2>Tracking history</h2><span class="muted"><?= count($shipment['events']) ?> scans</span></div>
                    <?php if ($shipment['events']): ?>
                        <ol class="timeline">
                            <?php foreach ($shipment['events'] as $event): ?>
                                <li><span class="timeline-dot <?= e(status_class($event['status'])) ?>"></span><div class="timeline-content"><div class="timeline-top"><strong><?= e($event['status']) ?></strong><time><?= e(format_datetime($event['event_time'])) ?></time></div><span><?= e($event['location']) ?></span><?php if ($event['notes']): ?><p><?= e($event['notes']) ?></p><?php endif; ?></div></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php else: ?>
                        <p class="muted">No tracking events yet.</p>
                    <?php endif; ?>
                </section>
            </div>
            <?php if ($user['role'] === 'staff' && (!$shipment['latest_event'] || $shipment['latest_event']['status'] !== 'Delivered')): ?>
                <section class="card event-form-card">
                    <div><div class="card-overline">KEEP THE JOURNEY UPDATED</div><h2>Add a tracking scan</h2></div>
                    <form method="post" class="event-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="add_event">
                        <input type="hidden" name="tracking_no" value="<?= e($shipment['tracking_no']) ?>">
                        <label>Status<select name="status" required><?php foreach (['In transit', 'At branch', 'Out for delivery', 'Delivered', 'Exception'] as $status): ?><option><?= e($status) ?></option><?php endforeach; ?></select></label>
                        <label>Location<input name="location" required placeholder="e.g. CDO Sorting Center"></label>
                        <label>Scan time<input name="event_time" type="datetime-local" value="<?= e(date('Y-m-d\TH:i')) ?>" required></label>
                        <label class="event-notes">Note <small>Optional</small><input name="notes" placeholder="Add a short delivery update"></label>
                        <button class="button primary" type="submit">Save scan</button>
                    </form>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    <?php elseif ($user['role'] === 'staff'): ?>
        <section class="welcome-row">
            <div><div class="card-overline">ADMIN DASHBOARD</div><h1>Welcome to the admin dashboard!</h1><p class="muted">Here’s a quick look at the deliveries. You can create a shipment or open one to add a tracking update.</p></div>
            <div class="today-label"><span class="today-dot"></span> READY TO HELP</div>
        </section>
        <nav class="dashboard-shortcuts" aria-label="Dashboard shortcuts">
            <a class="shortcut-link" href="#create-shipment">＋ Create a shipment</a>
            <a class="shortcut-link" href="#shipment-activity">View shipment activity ↓</a>
        </nav>
        <section class="stats-grid">
            <article class="stat-card"><span class="stat-label">TOTAL SHIPMENTS</span><strong><?= $stats['total'] ?></strong><span class="stat-foot">Across all routes</span></article>
            <article class="stat-card"><span class="stat-label">IN PROGRESS</span><strong><?= $stats['transit'] ?></strong><span class="stat-foot">On the delivery journey</span></article>
            <article class="stat-card"><span class="stat-label">DELIVERED</span><strong><?= $stats['delivered'] ?></strong><span class="stat-foot">Confirmed at destination</span></article>
            <article class="stat-card"><span class="stat-label">NEEDS ATTENTION</span><strong><?= $stats['exception'] ?></strong><span class="stat-foot">Shipment exceptions</span></article>
        </section>
        <div class="operations-grid">
            <section class="card new-shipment-card" id="create-shipment">
                <div class="card-heading"><div><div class="card-overline">START A JOURNEY</div><h2>Create shipment</h2></div><span class="heading-icon">＋</span></div>
                    <form method="post" class="form-stack">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="create_shipment">
                        <label>Sender name<input name="sender_name" maxlength="120" autocomplete="name" required></label>
                        <div class="form-pair"><label>Recipient name<input name="recipient_name" required></label><label>Destination city<input name="recipient_city" required></label></div>
                        <label>Delivery address<input name="recipient_address" required></label>
                        <label>Assign rider<select name="rider_id"><option value="">Unassigned</option><?php foreach ($riders as $rider): ?><option value="<?= e($rider['rider_id']) ?>"><?= e($rider['rider_name']) ?> · <?= e($rider['rider_id']) ?></option><?php endforeach; ?></select></label>
                        <div class="form-hint"><strong>Adding more than one parcel?</strong> Enter each parcel's weight separated by commas, for example <code>1.2, 0.8</code>. Parcel IDs will be generated automatically.</div>
                        <label>Parcel weights (kg)<input name="weights" placeholder="1.2, 0.8" required></label>
                        <button class="button primary full" type="submit">Save new shipment</button>
                    </form>
            </section>
            <section class="card shipment-table-card" id="shipment-activity">
                <div class="card-heading"><div><div class="card-overline">YOUR SHIPMENTS</div><h2>Shipment activity</h2><p class="table-help">Choose a tracking number to see parcel details and scan history.</p></div><span class="table-count"><?= count($shipments) ?> total</span></div>
                <?php if (!$shipments): ?>
                    <div class="empty-state compact"><span class="empty-icon">↗</span><h3>No shipments yet</h3><p>Create the first shipment to see it here.</p></div>
                <?php else: ?>
                    <div class="table-wrap"><table><thead><tr><th>TRACKING</th><th>RECIPIENT</th><th>STATUS</th><th>LAST SCAN</th><th>ACTIONS</th></tr></thead><tbody>
                    <?php foreach ($shipments as $row): ?>
                        <tr><td><a class="tracking-link" href="?shipment=<?= rawurlencode($row['tracking_no']) ?>"><?= e($row['tracking_no']) ?></a><span class="table-sub"><?= e($row['sender_name']) ?></span></td><td><?= e($row['recipient_name']) ?><span class="table-sub"><?= e($row['city']) ?></span></td><td><span class="status-pill <?= e(status_class($row['status'] ?? 'Accepted')) ?>"><?= e($row['status'] ?? 'No scan') ?></span></td><td><?= e(format_datetime($row['event_time'])) ?><span class="table-sub"><?= e($row['location'] ?? '—') ?></span></td><td><div class="shipment-actions"><a class="arrow-link" href="?shipment=<?= rawurlencode($row['tracking_no']) ?>">→</a><?php if ($row['status'] === 'Delivered'): ?><form method="post" onsubmit="return confirm('Delete this delivered shipment and its tracking history? This cannot be undone.');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_shipment"><input type="hidden" name="tracking_no" value="<?= e($row['tracking_no']) ?>"><button class="button delete-button" type="submit">Delete</button></form><?php endif; ?></div></td></tr>
                    <?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
        </div>
    <?php else: ?>
        <section class="welcome-row rider-welcome">
            <div><div class="card-overline">RIDER DASHBOARD</div><h1>Ready for your deliveries, <?= e(explode(' ', $user['full_name'])[0]) ?>?</h1><p class="muted">View your assigned shipments and open a tracking number for recipient details and delivery instructions.</p></div>
            <div class="rider-badge">Assigned to you</div>
        </section>
        <section class="rider-summary card">
            <div class="summary-icon">↗</div><div><strong><?= count($shipments) ?> shipment<?= count($shipments) === 1 ? '' : 's' ?> to deliver</strong><span>Delivered shipments are removed from your active delivery list.</span></div>
        </section>
        <section class="card shipment-table-card rider-table">
            <div class="card-heading"><div><div class="card-overline">ACTIVE ASSIGNMENTS</div><h2>Deliveries assigned to me</h2></div></div>
            <?php if (!$shipments): ?><div class="empty-state compact"><span class="empty-icon">⌁</span><h3>No active deliveries</h3><p>New shipments assigned to your rider profile will appear here.</p></div>
            <?php else: ?><div class="table-wrap"><table><thead><tr><th>TRACKING NUMBER</th><th>RECIPIENT</th><th>DELIVERY STATUS</th><th>LAST UPDATE</th><th></th></tr></thead><tbody><?php foreach ($shipments as $row): ?><tr><td><a class="tracking-link" href="?shipment=<?= rawurlencode($row['tracking_no']) ?>"><?= e($row['tracking_no']) ?></a><span class="table-sub">Sender: <?= e($row['sender_name']) ?></span></td><td><?= e($row['recipient_name']) ?><span class="table-sub"><?= e($row['city']) ?></span></td><td><span class="status-pill <?= e(status_class($row['status'] ?? 'Accepted')) ?>"><?= e($row['status'] ?? 'No scan') ?></span></td><td><?= e(format_datetime($row['event_time'])) ?><span class="table-sub"><?= e($row['location'] ?? '—') ?></span></td><td><a class="arrow-link" href="?shipment=<?= rawurlencode($row['tracking_no']) ?>">→</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        </section>
    <?php endif; ?>
    <footer class="footer"><span>Parcel Delivery and Shipment Tracking</span><span>IT30 Advanced Database System</span></footer>
</main>
</body>
</html>
