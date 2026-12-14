<?php
declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url = 'index.php'): void
{
    header('Location: ' . $url);
    exit;
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('index.php');
    }

    return $user;
}

function require_role(string $role): array
{
    $user = require_login();
    if ($user['role'] !== $role) {
        http_response_code(403);
        exit('You do not have permission to perform this action.');
    }

    return $user;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted) || !hash_equals(csrf_token(), $submitted)) {
        http_response_code(400);
        exit('Invalid form token. Please reload the page and try again.');
    }
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);

    return $flash;
}

function status_class(string $status): string
{
    return match ($status) {
        'Delivered' => 'delivered',
        'Exception' => 'exception',
        'Out for delivery' => 'out-for-delivery',
        'In transit', 'At branch' => 'in-transit',
        default => 'accepted',
    };
}

function latest_event(PDO $pdo, string $trackingNo): ?array
{
    $stmt = $pdo->prepare(
        'SELECT status, location, event_time
         FROM tracking_events
         WHERE tracking_no = ?
         ORDER BY event_time DESC, event_id DESC
         LIMIT 1'
    );
    $stmt->execute([$trackingNo]);

    return $stmt->fetch() ?: null;
}

function shipment_total_weight(PDO $pdo, string $trackingNo): float
{
    $stmt = $pdo->prepare('SELECT fn_shipment_total_weight(?) AS total_weight');
    $stmt->execute([$trackingNo]);
    $row = $stmt->fetch();

    return (float) ($row['total_weight'] ?? 0);
}

function shipment_for_tracking_number(PDO $pdo, string $trackingNo): ?array
{
    $trackingNo = strtoupper(trim($trackingNo));

    $stmt = $pdo->prepare(
        'SELECT sh.tracking_no, sh.created_at, re.recipient_name, re.city AS recipient_city,
                re.address AS recipient_address, ri.full_name AS rider_name,
                ev.status, ev.location, ev.event_time
         FROM shipments sh
         JOIN recipients re ON re.recipient_id = sh.recipient_id
         LEFT JOIN users ri ON ri.rider_id = sh.rider_id AND ri.role = "rider"
         LEFT JOIN tracking_events ev ON ev.event_id = (
             SELECT ev2.event_id FROM tracking_events ev2
             WHERE ev2.tracking_no = sh.tracking_no
             ORDER BY ev2.event_time DESC, ev2.event_id DESC LIMIT 1
         )
         WHERE sh.tracking_no = ?
         LIMIT 1'
    );
    $stmt->execute([$trackingNo]);
    $shipment = $stmt->fetch();

    if (!$shipment) {
        return null;
    }

    $parcelStmt = $pdo->prepare(
        'SELECT parcel_id, weight_kg FROM parcels WHERE tracking_no = ? ORDER BY parcel_id'
    );
    $parcelStmt->execute([$trackingNo]);
    $shipment['parcels'] = $parcelStmt->fetchAll();

    $eventStmt = $pdo->prepare(
        'SELECT status, location, event_time, notes
         FROM tracking_events
         WHERE tracking_no = ?
         ORDER BY event_time DESC, event_id DESC'
    );
    $eventStmt->execute([$trackingNo]);
    $shipment['events'] = $eventStmt->fetchAll();
    $shipment['latest_event'] = $shipment['events'][0] ?? null;

    return $shipment;
}

function shipment_for_user(PDO $pdo, string $trackingNo, array $user): ?array
{
    if (!in_array($user['role'], ['staff', 'rider'], true)) {
        return null;
    }

    $trackingNo = strtoupper(trim($trackingNo));

    $sql = 'SELECT sh.tracking_no, sh.created_at, se.sender_name, re.recipient_name,
                   re.city AS recipient_city, re.address AS recipient_address,
                   ri.full_name AS rider_name, se.sender_id
            FROM shipments sh
            JOIN senders se ON se.sender_id = sh.sender_id
            JOIN recipients re ON re.recipient_id = sh.recipient_id
            LEFT JOIN users ri ON ri.rider_id = sh.rider_id AND ri.role = "rider"
            WHERE sh.tracking_no = ?';
    $params = [$trackingNo];

    if ($user['role'] === 'rider') {
        $sql .= ' AND ri.user_id = ?';
        $params[] = $user['user_id'];
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $shipment = $stmt->fetch();

    if (!$shipment) {
        return null;
    }

    $parcelStmt = $pdo->prepare(
        'SELECT parcel_id, weight_kg FROM parcels WHERE tracking_no = ? ORDER BY parcel_id'
    );
    $parcelStmt->execute([$trackingNo]);
    $shipment['parcels'] = $parcelStmt->fetchAll();

    $eventStmt = $pdo->prepare(
        'SELECT status, location, event_time, notes
         FROM tracking_events
         WHERE tracking_no = ?
         ORDER BY event_time DESC, event_id DESC'
    );
    $eventStmt->execute([$trackingNo]);
    $shipment['events'] = $eventStmt->fetchAll();
    $shipment['latest_event'] = $shipment['events'][0] ?? null;

    return $shipment;
}

function format_datetime(?string $dateTime): string
{
    if (!$dateTime) {
        return '—';
    }

    return date('M j, Y · g:i A', strtotime($dateTime));
}
