<?php
// Admin API. One endpoint, selected by ?action= — the shape the original
// Craveh admin panel used, kept so the existing API documentation still
// describes the system.
//
// Rewritten against orders + order_items (the old version read client_orders
// and parsed items out of a JSON column), and every query is parameterised.

require_once __DIR__ . '/bootstrap.php';

const ORDER_STATUSES = ['pending', 'confirmed', 'preparing', 'out_for_delivery', 'delivered', 'cancelled'];
const TERMINAL_STATUSES = ['delivered', 'cancelled'];
const MENU_CATEGORIES = ['Appetizers', 'Main Course', 'Desserts', 'Beverages', 'Sides'];
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

// Every action below this line requires an administrator. The role is looked
// up in the database on each request, not read from the session.
$adminId = requireAdmin();
$action = $_GET['action'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

switch ($action) {

    // ── Dashboard ────────────────────────────────────────────────────────
    case 'get_stats': {
        // Revenue counts delivered orders only — an order that was placed is
        // not money until it arrives.
        $revenue = $conn->query(
            "SELECT COALESCE(SUM(total_amount), 0) AS total FROM orders
             WHERE DATE(created_at) = CURDATE() AND status = 'delivered'"
        )->fetch_assoc()['total'];

        $pending = $conn->query(
            "SELECT COUNT(*) AS c FROM orders
             WHERE status IN ('pending', 'confirmed', 'preparing', 'out_for_delivery')"
        )->fetch_assoc()['c'];

        $todayCount = $conn->query(
            "SELECT COUNT(*) AS c FROM orders WHERE DATE(created_at) = CURDATE()"
        )->fetch_assoc()['c'];

        $awaitingPayment = $conn->query(
            "SELECT COUNT(*) AS c FROM orders
             WHERE payment_method = 'gcash' AND payment_status = 'pending'"
        )->fetch_assoc()['c'];

        $recent = $conn->query(
            "SELECT o.id, o.status, o.total_amount, o.payment_status, o.created_at, u.name AS customer_name
             FROM orders o JOIN users u ON u.id = o.user_id
             ORDER BY o.created_at DESC LIMIT 5"
        )->fetch_all(MYSQLI_ASSOC);

        respond([
            'success' => true,
            'todayRevenue' => (float) $revenue,
            'pendingOrders' => (int) $pending,
            'totalOrdersToday' => (int) $todayCount,
            'awaitingPayment' => (int) $awaitingPayment,
            'recentOrders' => array_map(static fn($r) => [
                'id' => (int) $r['id'],
                'status' => $r['status'],
                'total' => (float) $r['total_amount'],
                'paymentStatus' => $r['payment_status'],
                'customerName' => $r['customer_name'],
                'createdAt' => $r['created_at'],
            ], $recent),
        ]);
    }

    // ── Orders ───────────────────────────────────────────────────────────
    case 'get_orders': {
        $status = (string) ($_GET['status'] ?? '');
        $search = trim((string) ($_GET['search'] ?? ''));

        // Conditions are assembled, but every value still travels as a bound
        // parameter — never concatenated into the SQL.
        $where = [];
        $params = [];
        $types = '';

        if ($status !== '' && in_array($status, ORDER_STATUSES, true)) {
            $where[] = 'o.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        if ($search !== '') {
            $where[] = '(u.name LIKE ? OR u.email LIKE ? OR o.id = ?)';
            $like = '%' . $search . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = ctype_digit($search) ? (int) $search : 0;
            $types .= 'ssi';
        }
        $clause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $conn->prepare(
            "SELECT o.id, o.total_amount, o.delivery_address, o.delivery_lat, o.delivery_lng,
                    o.phone, o.status, o.payment_method, o.payment_status, o.created_at,
                    o.dispatched_at, u.name AS customer_name, u.email AS customer_email,
                    (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count
             FROM orders o
             JOIN users u ON u.id = o.user_id
             $clause
             ORDER BY o.created_at DESC
             LIMIT 200"
        );
        if ($params) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        respond([
            'success' => true,
            'orders' => array_map(static fn($r) => [
                'id' => (int) $r['id'],
                'customerName' => $r['customer_name'],
                'customerEmail' => $r['customer_email'],
                'total' => (float) $r['total_amount'],
                'address' => $r['delivery_address'],
                'hasLocation' => $r['delivery_lat'] !== null,
                'phone' => $r['phone'],
                'status' => $r['status'],
                'paymentMethod' => $r['payment_method'],
                'paymentStatus' => $r['payment_status'],
                'itemCount' => (int) $r['item_count'],
                'createdAt' => $r['created_at'],
                'dispatchedAt' => $r['dispatched_at'],
            ], $rows),
        ]);
    }

    case 'get_order': {
        $orderId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$orderId) {
            fail('A valid order id is required', 400);
        }

        $stmt = $conn->prepare(
            'SELECT o.*, u.name AS customer_name, u.email AS customer_email
             FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = ?'
        );
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$order) {
            fail('Order not found', 404);
        }

        $stmt = $conn->prepare(
            'SELECT menu_item_id, menu_item_name, quantity, price_at_purchase
             FROM order_items WHERE order_id = ? ORDER BY id'
        );
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $stmt = $conn->prepare(
            'SELECT h.from_status, h.to_status, h.source, h.note, h.created_at, u.name AS changed_by_name
             FROM order_status_history h
             LEFT JOIN users u ON u.id = h.changed_by
             WHERE h.order_id = ? ORDER BY h.id'
        );
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        respond([
            'success' => true,
            'order' => [
                'id' => (int) $order['id'],
                'customerName' => $order['customer_name'],
                'customerEmail' => $order['customer_email'],
                'total' => (float) $order['total_amount'],
                'address' => $order['delivery_address'],
                'lat' => $order['delivery_lat'] === null ? null : (float) $order['delivery_lat'],
                'lng' => $order['delivery_lng'] === null ? null : (float) $order['delivery_lng'],
                'phone' => $order['phone'],
                'status' => $order['status'],
                'paymentMethod' => $order['payment_method'],
                'paymentStatus' => $order['payment_status'],
                'paymentReference' => $order['payment_reference'],
                'createdAt' => $order['created_at'],
                'dispatchedAt' => $order['dispatched_at'],
                'deliveredAt' => $order['delivered_at'],
            ],
            'items' => array_map(static fn($i) => [
                'menuItemId' => (int) $i['menu_item_id'],
                'name' => $i['menu_item_name'],
                'quantity' => (int) $i['quantity'],
                'price' => (float) $i['price_at_purchase'],
            ], $items),
            'history' => array_map(static fn($h) => [
                'from' => $h['from_status'],
                'to' => $h['to_status'],
                'source' => $h['source'],
                'note' => $h['note'],
                'changedBy' => $h['changed_by_name'],
                'at' => $h['created_at'],
            ], $history),
        ]);
    }

    case 'update_order_status': {
        if (!$isPost) {
            fail('POST required', 405);
        }
        $input = readJsonBody();
        $orderId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $newStatus = (string) ($input['status'] ?? '');

        if (!$orderId) {
            fail('A valid order id is required', 400);
        }
        if (!in_array($newStatus, ORDER_STATUSES, true)) {
            fail('Invalid status', 400);
        }

        $conn->begin_transaction();
        try {
            // Lock the row: two staff members on the orders screen at once
            // must not both read 'preparing' and each write a different
            // next status.
            $stmt = $conn->prepare('SELECT status FROM orders WHERE id = ? FOR UPDATE');
            $stmt->bind_param('i', $orderId);
            $stmt->execute();
            $current = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$current) {
                $conn->rollback();
                fail('Order not found', 404);
            }
            $from = $current['status'];

            if ($from === $newStatus) {
                $conn->rollback();
                respond(['success' => true, 'status' => $newStatus, 'unchanged' => true]);
            }
            // Delivered and cancelled are final. Reopening one would make the
            // audit trail describe something that cannot have happened.
            if (in_array($from, TERMINAL_STATUSES, true)) {
                $conn->rollback();
                fail("An order that is already $from cannot be changed", 409);
            }

            // dispatched_at and delivered_at are stamped by the transition
            // itself, so the tracker never has to guess when the courier left.
            $stmt = $conn->prepare(
                "UPDATE orders
                 SET status = ?,
                     dispatched_at = IF(? = 'out_for_delivery', COALESCE(dispatched_at, CURRENT_TIMESTAMP), dispatched_at),
                     delivered_at  = IF(? = 'delivered',        COALESCE(delivered_at,  CURRENT_TIMESTAMP), delivered_at)
                 WHERE id = ?"
            );
            $stmt->bind_param('sssi', $newStatus, $newStatus, $newStatus, $orderId);
            $stmt->execute();
            $stmt->close();

            $stmt = $conn->prepare(
                "INSERT INTO order_status_history (order_id, from_status, to_status, source, changed_by)
                 VALUES (?, ?, ?, 'admin', ?)"
            );
            $stmt->bind_param('issi', $orderId, $from, $newStatus, $adminId);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('admin update_order_status failed: ' . $e);
            fail('Could not update the order', 500);
        }

        respond(['success' => true, 'from' => $from, 'status' => $newStatus]);
    }

    // ── Menu ─────────────────────────────────────────────────────────────
    case 'get_menu_items': {
        $rows = $conn->query(
            'SELECT id, name, description, price, image_url, category, is_available
             FROM menu_items ORDER BY category, name'
        )->fetch_all(MYSQLI_ASSOC);

        respond([
            'success' => true,
            'categories' => MENU_CATEGORIES,
            'items' => array_map(static fn($r) => [
                'id' => (int) $r['id'],
                'name' => $r['name'],
                'description' => $r['description'],
                'price' => (float) $r['price'],
                'image' => $r['image_url'],
                'category' => $r['category'],
                'isAvailable' => (bool) $r['is_available'],
            ], $rows),
        ]);
    }

    case 'save_menu_item': {
        if (!$isPost) {
            fail('POST required', 405);
        }
        $input = readJsonBody();
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $category = trim((string) ($input['category'] ?? ''));
        $image = trim((string) ($input['image'] ?? ''));
        $price = filter_var($input['price'] ?? null, FILTER_VALIDATE_FLOAT);
        $available = !empty($input['isAvailable']) ? 1 : 0;

        if ($name === '' || mb_strlen($name) > 255) {
            fail('Name is required (max 255 characters)', 400);
        }
        if ($price === false || $price < 0 || $price > 100000) {
            fail('Price must be a number between 0 and 100000', 400);
        }
        if ($category === '') {
            fail('Category is required', 400);
        }

        if ($id) {
            $stmt = $conn->prepare(
                'UPDATE menu_items SET name = ?, description = ?, price = ?, image_url = ?, category = ?, is_available = ?
                 WHERE id = ?'
            );
            $stmt->bind_param('ssdssii', $name, $description, $price, $image, $category, $available, $id);
            $stmt->execute();
            $stmt->close();
            respond(['success' => true, 'id' => $id]);
        }

        $stmt = $conn->prepare(
            'INSERT INTO menu_items (name, description, price, image_url, category, is_available)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('ssdssi', $name, $description, $price, $image, $category, $available);
        $stmt->execute();
        $newId = (int) $stmt->insert_id;
        $stmt->close();

        respond(['success' => true, 'id' => $newId]);
    }

    case 'delete_menu_item': {
        if (!$isPost) {
            fail('POST required', 405);
        }
        $input = readJsonBody();
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            fail('A valid id is required', 400);
        }

        // order_items keeps the name and price it was bought at, so deleting
        // a menu item never corrupts past orders. It would still disrupt an
        // order being prepared right now, so that is blocked.
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS c FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             WHERE oi.menu_item_id = ?
               AND o.status IN ('pending', 'confirmed', 'preparing', 'out_for_delivery')"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $inProgress = (int) $stmt->get_result()->fetch_assoc()['c'];
        $stmt->close();

        if ($inProgress > 0) {
            fail('This item is part of an order in progress. Mark it unavailable instead.', 409);
        }

        $stmt = $conn->prepare('DELETE FROM menu_items WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();

        respond(['success' => true]);
    }

    case 'upload_image': {
        if (!$isPost || empty($_FILES['image'])) {
            fail('No file uploaded', 400);
        }
        $file = $_FILES['image'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            fail('Upload failed', 400);
        }
        if ($file['size'] > MAX_IMAGE_BYTES) {
            fail('File must be under 5MB', 400);
        }

        // The browser's declared MIME type is just a claim. Read the actual
        // image header instead, and derive the extension from that — an
        // attacker-supplied filename must never decide what lands on disk.
        $info = @getimagesize($file['tmp_name']);
        $allowed = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
        ];
        if (!$info || !isset($allowed[$info[2]])) {
            fail('Only JPG, PNG, GIF and WEBP images are allowed', 400);
        }

        $dir = __DIR__ . '/../uploads/menu/';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            fail('Upload directory could not be created', 500);
        }

        $filename = 'menu_' . bin2hex(random_bytes(8)) . '.' . $allowed[$info[2]];
        if (!move_uploaded_file($file['tmp_name'], $dir . $filename)) {
            fail('Upload failed', 500);
        }

        respond(['success' => true, 'url' => 'uploads/menu/' . $filename]);
    }

    default:
        fail('Unknown action', 400);
}
