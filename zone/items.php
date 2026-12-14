<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

require_role('zone');

$user = current_user();
$zoneId = (int)$user['zone_id'];
$userId = (int)$user['id'];

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$error = '';
$success = isset($_GET['success']) && $_GET['success'] === '1';

$category = '';
$itemName = '';
$unit = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } else {

        $category = trim($_POST['category'] ?? '');
        $itemName = trim($_POST['item_name'] ?? '');
        $unit = trim($_POST['unit'] ?? '');

        if ($category === '' || $itemName === '' || $unit === '') {
            $error = 'Please fill in all three fields.';
        } elseif (
            mb_strlen($category) > 100 ||
            mb_strlen($itemName) > 255 ||
            mb_strlen($unit) > 50
        ) {
            $error = 'One or more fields exceed the allowed length.';
        } else {
            try {
                $conn->beginTransaction();

                // Confirm that the user's zone still exists.
                $checkZone = $conn->prepare("
                    SELECT id
                    FROM zones
                    WHERE id = ?
                    LIMIT 1
                ");
                $checkZone->execute([$zoneId]);

                if (!$checkZone->fetch()) {
                    throw new RuntimeException('Your assigned zone could not be found.');
                }

                // Add item to the shared catalogue.
                $stmt = $conn->prepare("
                    INSERT INTO items (
                        category,
                        item_name,
                        unit,
                        created_by_zone_id,
                        created_by_user_id
                    ) VALUES (?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $category,
                    $itemName,
                    $unit,
                    $zoneId,
                    $userId
                ]);

                $itemId = (int)$conn->lastInsertId();

                // Record the action in the audit log.
                $log = $conn->prepare("
                    INSERT INTO submission_logs (
                        zone_id,
                        user_id,
                        submission_id,
                        action,
                        details
                    ) VALUES (?, ?, NULL, ?, ?)
                ");

                $log->execute([
                    $zoneId,
                    $userId,
                    'ITEM_CREATED',
                    'Created shared item: ' . $category . ' / ' .
                    $itemName . ' / ' . $unit . ' (Item ID: ' . $itemId . ')'
                ]);

                $conn->commit();

                header('Location: items.php?success=1');
                exit;

            } catch (PDOException $e) {

                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }

                if ($e->getCode() === '23000') {
                    $error = 'This item already exists in the shared catalogue with the same category, name and unit.';
                } else {
                    error_log('Item creation error: ' . $e->getMessage());
                    $error = 'Unable to add the item. Please try again.';
                }

            } catch (Throwable $e) {

                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }

                error_log('Item creation error: ' . $e->getMessage());
                $error = 'Unable to add the item. Please contact the administrator.';
            }
        }
    }
}

// Search shared catalogue.
$search = trim($_GET['q'] ?? '');

try {
    if ($search !== '') {
        $stmt = $conn->prepare("
            SELECT
                i.id,
                i.category,
                i.item_name,
                i.unit,
                i.created_at,
                z.name AS creator_zone,
                u.username AS creator_username
            FROM items i
            LEFT JOIN zones z
                ON z.id = i.created_by_zone_id
            LEFT JOIN users u
                ON u.id = i.created_by_user_id
            WHERE i.category LIKE ?
               OR i.item_name LIKE ?
               OR i.unit LIKE ?
            ORDER BY i.category, i.item_name
        ");

        $term = '%' . $search . '%';
        $stmt->execute([$term, $term, $term]);

    } else {
        $stmt = $conn->query("
            SELECT
                i.id,
                i.category,
                i.item_name,
                i.unit,
                i.created_at,
                z.name AS creator_zone,
                u.username AS creator_username
            FROM items i
            LEFT JOIN zones z
                ON z.id = i.created_by_zone_id
            LEFT JOIN users u
                ON u.id = i.created_by_user_id
            ORDER BY i.category, i.item_name
        ");
    }

    $items = $stmt->fetchAll();

    $countStmt = $conn->query("SELECT COUNT(*) FROM items");
    $totalItems = (int)$countStmt->fetchColumn();

} catch (PDOException $e) {
    error_log('Shared catalogue error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load the shared item catalogue.');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Shared Item Catalogue | Agriculture Stock Management</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            background: #f3f7f2;
            color: #26372b;
            font-family: Arial, sans-serif;
        }

        .topbar {
            background: #176b3a;
            color: white;
            padding: 17px 0;
        }

        .brand {
            font-size: 18px;
            font-weight: 700;
        }

        .page-title {
            color: #174d2d;
            font-weight: 700;
        }

        .subtitle {
            color: #718174;
        }

        .panel {
            background: white;
            border: 1px solid #e1eae1;
            border-radius: 12px;
            padding: 24px;
            box-shadow: 0 3px 12px rgba(25, 70, 40, .04);
        }

        .form-label {
            font-weight: 600;
            font-size: 14px;
        }

        .form-control {
            padding: 11px;
            border-color: #dce6dc;
        }

        .form-control:focus {
            border-color: #176b3a;
            box-shadow: 0 0 0 .2rem rgba(23, 107, 58, .12);
        }

        .btn-agri {
            background: #176b3a;
            color: white;
            border: none;
        }

        .btn-agri:hover {
            background: #10552d;
            color: white;
        }

        .table thead th {
            background: #edf5ee;
            color: #285538;
            font-size: 13px;
            white-space: nowrap;
        }

        .table td {
            vertical-align: middle;
            font-size: 14px;
        }

        .count {
            color: #176b3a;
            font-size: 26px;
            font-weight: 700;
        }

        .footer {
            color: #829084;
            font-size: 12px;
            padding: 25px 0;
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <div class="brand">AGRICULTURE STOCK MANAGEMENT</div>
            <small>Shared Agriculture Items Catalogue</small>
        </div>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            Back to Dashboard
        </a>
    </div>
</header>

<main class="container py-4">

    <div class="mb-4">
        <h3 class="page-title">Shared Item Catalogue</h3>
        <p class="subtitle">
            Add agricultural items and make them available to all zones.
        </p>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success">
            Item added successfully. It is now available in the shared catalogue.
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">

        <div class="col-lg-4">

            <div class="panel">
                <h5 class="page-title mb-3">Add New Item</h5>

                <p class="subtitle small">
                    The item will be shared with every registered zone.
                </p>

                <form method="POST" action="items.php">

                    <input type="hidden" name="csrf_token"
                           value="<?= e(csrf_token()) ?>">

                    <div class="mb-3">
                        <label class="form-label">Item Category</label>
                        <input type="text"
                               name="category"
                               class="form-control"
                               maxlength="100"
                               value="<?= e($category) ?>"
                               placeholder="Example: Food Grains"
                               required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Item Name</label>
                        <input type="text"
                               name="item_name"
                               class="form-control"
                               maxlength="255"
                               value="<?= e($itemName) ?>"
                               placeholder="Example: Rice"
                               required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Unit</label>
                        <input type="text"
                               name="unit"
                               class="form-control"
                               maxlength="50"
                               value="<?= e($unit) ?>"
                               placeholder="Example: Kg, Quintal, Litre"
                               required>
                    </div>

                    <button type="submit" class="btn btn-agri w-100">
                        Add to Shared Catalogue
                    </button>

                </form>
            </div>

        </div>

        <div class="col-lg-8">

            <div class="panel mb-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="subtitle small">TOTAL REGISTERED ITEMS</div>
                        <div class="count">
                            <?= number_format($totalItems) ?>
                        </div>
                    </div>
                    <div style="font-size:35px;">&#127793;</div>
                </div>
            </div>

            <div class="panel">

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="page-title mb-0">Available Items</h5>
                    <span class="subtitle small">
                        <?= count($items) ?> result(s)
                    </span>
                </div>

                <form method="GET" action="items.php" class="mb-3">
                    <div class="input-group">
                        <input type="text"
                               name="q"
                               class="form-control"
                               placeholder="Search category, item or unit..."
                               value="<?= e($search) ?>">

                        <button class="btn btn-agri" type="submit">
                            Search
                        </button>

                        <?php if ($search !== ''): ?>
                            <a href="items.php" class="btn btn-outline-secondary">
                                Clear
                            </a>
                        <?php endif; ?>
                    </div>
                </form>

                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Category</th>
                                <th>Item Name</th>
                                <th>Unit</th>
                                <th>Added By</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php if (empty($items)): ?>
                            <tr>
                                <td colspan="5" class="text-center text-muted py-4">
                                    No items found.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($items as $index => $item): ?>
                                <tr>
                                    <td><?= $index + 1 ?></td>
                                    <td><?= e($item['category']) ?></td>
                                    <td class="fw-semibold">
                                        <?= e($item['item_name']) ?>
                                    </td>
                                    <td><?= e($item['unit']) ?></td>
                                    <td>
                                        <?php if ($item['creator_zone']): ?>
                                            <?= e($item['creator_zone']) ?>
                                            <br>
                                            <small class="text-muted">
                                                <?= e($item['creator_username'] ?? '') ?>
                                            </small>
                                        <?php else: ?>
                                            <span class="text-muted">
                                                Existing item
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            </div>
        </div>

    </div>

    <div class="footer text-center">
        Agriculture Stock Management System
    </div>

</main>

</body>
</html>
