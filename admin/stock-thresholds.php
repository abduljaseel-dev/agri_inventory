<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

require_role('admin');

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = '';
$message_type = 'success';

$selected_zone = (int)($_GET['zone_id'] ?? 0);
$search = trim($_GET['search'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $message = 'Invalid security token. Please refresh the page.';
        $message_type = 'danger';
    } else {

        $action = $_POST['action'] ?? '';

        try {

            // ADD OR UPDATE THRESHOLD
            if ($action === 'save_threshold') {

                $zone_id = (int)($_POST['zone_id'] ?? 0);
                $item_id = (int)($_POST['item_id'] ?? 0);
                $minimum_stock = trim($_POST['minimum_stock'] ?? '');

                if ($zone_id <= 0 || $item_id <= 0) {
                    throw new Exception('Please select a valid zone and item.');
                }

                if (
                    $minimum_stock === '' ||
                    !is_numeric($minimum_stock) ||
                    !is_finite((float)$minimum_stock) ||
                    (float)$minimum_stock < 0 ||
                    (float)$minimum_stock > 9999999999.99
                ) {
                    throw new Exception('Enter a valid non-negative minimum stock quantity.');
                }

                // Verify zone
                $check = $conn->prepare(
                    "SELECT id FROM zones WHERE id = ?"
                );
                $check->execute([$zone_id]);

                if (!$check->fetch()) {
                    throw new Exception('Selected zone does not exist.');
                }

                // Verify item
                $check = $conn->prepare(
                    "SELECT id FROM items WHERE id = ?"
                );
                $check->execute([$item_id]);

                if (!$check->fetch()) {
                    throw new Exception('Selected item does not exist.');
                }

                // Insert new threshold or update existing one
                $stmt = $conn->prepare(
                    "INSERT INTO zone_item_stock_thresholds
                        (zone_id, item_id, minimum_stock)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        minimum_stock = VALUES(minimum_stock)"
                );

                $stmt->execute([
                    $zone_id,
                    $item_id,
                    number_format((float)$minimum_stock, 2, '.', '')
                ]);

                $message = 'Stock threshold saved successfully.';
                $selected_zone = $zone_id;
            }

            // DELETE THRESHOLD
            elseif ($action === 'delete_threshold') {

                $threshold_id = (int)($_POST['threshold_id'] ?? 0);

                if ($threshold_id <= 0) {
                    throw new Exception('Invalid threshold selected.');
                }

                $stmt = $conn->prepare(
                    "DELETE FROM zone_item_stock_thresholds
                     WHERE id = ?"
                );

                $stmt->execute([$threshold_id]);

                if ($stmt->rowCount() !== 1) {
                    throw new Exception('Threshold not found.');
                }

                $message = 'Stock threshold deleted successfully.';
            }

            else {
                throw new Exception('Invalid request.');
            }

        } catch (Throwable $ex) {

            $message = $ex instanceof PDOException &&
                       $ex->getCode() === '23000'
                ? 'Invalid zone or item selection.'
                : $ex->getMessage();

            $message_type = 'danger';
        }
    }
}

// FETCH ZONES
$zones = $conn->query(
    "SELECT id, name FROM zones ORDER BY name"
)->fetchAll();

// FETCH ITEMS
$items = $conn->query(
    "SELECT id, category, item_name, unit
     FROM items
     ORDER BY category, item_name"
)->fetchAll();

// FETCH THRESHOLDS
$sql = "
    SELECT
        t.id,
        t.zone_id,
        t.item_id,
        t.minimum_stock,
        t.updated_at,
        z.name AS zone_name,
        i.category,
        i.item_name,
        i.unit
    FROM zone_item_stock_thresholds t
    INNER JOIN zones z ON z.id = t.zone_id
    INNER JOIN items i ON i.id = t.item_id
    WHERE 1 = 1
";

$params = [];

if ($selected_zone > 0) {
    $sql .= " AND t.zone_id = ?";
    $params[] = $selected_zone;
}

if ($search !== '') {
    $sql .= " AND (
        z.name LIKE ?
        OR i.category LIKE ?
        OR i.item_name LIKE ?
    )";

    $term = '%' . $search . '%';

    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$sql .= " ORDER BY z.name, i.category, i.item_name";

$stmt = $conn->prepare($sql);
$stmt->execute($params);

$thresholds = $stmt->fetchAll();

$total_thresholds = (int)$conn->query(
    "SELECT COUNT(*) FROM zone_item_stock_thresholds"
)->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Stock Thresholds | Agriculture Inventory</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            background: #f4f7f5;
            color: #263b2e;
        }

        .page-heading {
            color: #176b3a;
            font-weight: 700;
        }

        .management-card {
            border: 0;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0,0,0,.045);
        }

        .table thead th {
            background: #e8f3eb;
            color: #245b39;
            white-space: nowrap;
        }

        .table td {
            vertical-align: middle;
        }

        .stat-number {
            color: #176b3a;
            font-weight: 700;
        }

        .form-label {
            font-weight: 600;
        }
    </style>
</head>

<body>

<nav class="navbar navbar-dark bg-success px-4">

    <a class="navbar-brand fw-bold" href="dashboard.php">
        🌱 Agriculture Inventory
    </a>

    <div class="d-flex gap-3 align-items-center">

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            Dashboard
        </a>

        <form method="POST" action="../auth/logout.php" class="m-0">
            <input type="hidden" name="csrf_token"
                   value="<?= e(csrf_token()) ?>">

            <button class="btn btn-light btn-sm">Logout</button>
        </form>

    </div>
</nav>

<div class="container-fluid px-4 py-4">

    <div class="mb-4">
        <h2 class="page-heading">Stock Threshold Management</h2>

        <p class="text-muted">
            Configure minimum stock quantities separately for each zone and item.
        </p>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= e($message_type) ?> alert-dismissible fade show">
            <?= e($message) ?>

            <button type="button" class="btn-close"
                    data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- SUMMARY -->
    <div class="row g-3 mb-4">

        <div class="col-md-4">
            <div class="card management-card">
                <div class="card-body">
                    <div class="text-muted">Total Configured Thresholds</div>
                    <h3 class="stat-number"><?= $total_thresholds ?></h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card management-card">
                <div class="card-body">
                    <div class="text-muted">Registered Zones</div>
                    <h3 class="stat-number"><?= count($zones) ?></h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card management-card">
                <div class="card-body">
                    <div class="text-muted">Available Items</div>
                    <h3 class="stat-number"><?= count($items) ?></h3>
                </div>
            </div>
        </div>

    </div>

    <!-- ADD / UPDATE THRESHOLD -->
    <div class="card management-card mb-4">

        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Set Minimum Stock Threshold</h5>
        </div>

        <div class="card-body">

            <?php if (!$zones || !$items): ?>

                <div class="alert alert-warning mb-0">
                    Please ensure that at least one zone and one catalogue item exist.
                </div>

            <?php else: ?>

                <form method="POST" class="row g-3">

                    <input type="hidden" name="csrf_token"
                           value="<?= e(csrf_token()) ?>">

                    <input type="hidden" name="action"
                           value="save_threshold">

                    <div class="col-md-4">

                        <label class="form-label">Select Zone</label>

                        <select name="zone_id" class="form-select" required>

                            <option value="">Choose zone</option>

                            <?php foreach ($zones as $zone): ?>

                                <option value="<?= (int)$zone['id'] ?>"
                                    <?= $selected_zone === (int)$zone['id']
                                        ? 'selected' : '' ?>>

                                    <?= e($zone['name']) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="col-md-4">

                        <label class="form-label">Select Item</label>

                        <select name="item_id" class="form-select" required>

                            <option value="">Choose item</option>

                            <?php foreach ($items as $item): ?>

                                <option value="<?= (int)$item['id'] ?>">

                                    <?= e($item['category']) ?>
                                    —
                                    <?= e($item['item_name']) ?>
                                    (<?= e($item['unit']) ?>)

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="col-md-4">

                        <label class="form-label">Minimum Stock Quantity</label>

                        <input type="number"
                               name="minimum_stock"
                               class="form-control"
                               min="0"
                               max="9999999999.99"
                               step="0.01"
                               placeholder="Enter minimum quantity"
                               required>

                    </div>

                    <div class="col-12">

                        <button type="submit" class="btn btn-success px-4">
                            Save Threshold
                        </button>

                    </div>

                </form>

                <div class="form-text mt-3">
                    Saving an existing zone and item combination updates
                    its threshold instead of creating a duplicate.
                </div>

            <?php endif; ?>

        </div>
    </div>

    <!-- SEARCH AND FILTER -->
    <div class="card management-card mb-4">

        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Search and Filter Thresholds</h5>
        </div>

        <div class="card-body">

            <form method="GET" class="row g-3">

                <div class="col-md-4">

                    <label class="form-label">Filter by Zone</label>

                    <select name="zone_id" class="form-select">

                        <option value="0">All Zones</option>

                        <?php foreach ($zones as $zone): ?>

                            <option value="<?= (int)$zone['id'] ?>"
                                <?= $selected_zone === (int)$zone['id']
                                    ? 'selected' : '' ?>>

                                <?= e($zone['name']) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="col-md-5">

                    <label class="form-label">Search</label>

                    <input type="text"
                           name="search"
                           class="form-control"
                           value="<?= e($search) ?>"
                           placeholder="Search zone, category or item">

                </div>

                <div class="col-md-3 d-flex align-items-end gap-2">

                    <button class="btn btn-success">
                        Apply Filters
                    </button>

                    <a href="stock-thresholds.php"
                       class="btn btn-outline-secondary">
                        Reset
                    </a>

                </div>

            </form>

        </div>
    </div>

    <!-- THRESHOLD LIST -->
    <div class="card management-card">

        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Configured Stock Thresholds</h5>
        </div>

        <div class="card-body">

            <div class="table-responsive">

                <table class="table table-bordered table-hover align-middle">

                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Zone</th>
                            <th>Category</th>
                            <th>Item</th>
                            <th>Unit</th>
                            <th>Minimum Stock</th>
                            <th>Last Updated</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$thresholds): ?>

                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">
                                No stock thresholds configured yet.
                            </td>
                        </tr>

                    <?php endif; ?>

                    <?php foreach ($thresholds as $index => $threshold): ?>

                        <tr>

                            <td><?= $index + 1 ?></td>

                            <td class="fw-semibold">
                                <?= e($threshold['zone_name']) ?>
                            </td>

                            <td><?= e($threshold['category']) ?></td>

                            <td><?= e($threshold['item_name']) ?></td>

                            <td><?= e($threshold['unit']) ?></td>

                            <td class="fw-bold text-success">
                                <?= number_format(
                                    (float)$threshold['minimum_stock'],
                                    2
                                ) ?>
                            </td>

                            <td>
                                <?= e($threshold['updated_at']) ?>
                            </td>

                            <td>

                                <div class="d-flex flex-wrap gap-2">

                                    <button type="button"
                                            class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal"
                                            data-bs-target="#edit<?= (int)$threshold['id'] ?>">
                                        Edit
                                    </button>

                                    <form method="POST"
                                          onsubmit="return confirm('Delete this stock threshold?');">

                                        <input type="hidden" name="csrf_token"
                                               value="<?= e(csrf_token()) ?>">

                                        <input type="hidden" name="action"
                                               value="delete_threshold">

                                        <input type="hidden" name="threshold_id"
                                               value="<?= (int)$threshold['id'] ?>">

                                        <button class="btn btn-sm btn-outline-danger">
                                            Delete
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        </div>
    </div>

</div>

<!-- EDIT MODALS -->
<?php foreach ($thresholds as $threshold): ?>

<div class="modal fade"
     id="edit<?= (int)$threshold['id'] ?>"
     tabindex="-1"
     aria-hidden="true">

    <div class="modal-dialog">

        <div class="modal-content">

            <form method="POST">

                <div class="modal-header">

                    <h5 class="modal-title">Edit Stock Threshold</h5>

                    <button type="button" class="btn-close"
                            data-bs-dismiss="modal"></button>

                </div>

                <div class="modal-body">

                    <input type="hidden" name="csrf_token"
                           value="<?= e(csrf_token()) ?>">

                    <input type="hidden" name="action"
                           value="save_threshold">

                    <input type="hidden" name="zone_id"
                           value="<?= (int)$threshold['zone_id'] ?>">

                    <input type="hidden" name="item_id"
                           value="<?= (int)$threshold['item_id'] ?>">

                    <div class="mb-3">

                        <label class="form-label">Zone</label>

                        <input type="text" class="form-control"
                               value="<?= e($threshold['zone_name']) ?>"
                               disabled>

                    </div>

                    <div class="mb-3">

                        <label class="form-label">Item</label>

                        <input type="text" class="form-control"
                               value="<?= e($threshold['item_name']) ?>"
                               disabled>

                    </div>

                    <div class="mb-3">

                        <label class="form-label">Minimum Stock Quantity</label>

                        <input type="number"
                               name="minimum_stock"
                               class="form-control"
                               min="0"
                               max="9999999999.99"
                               step="0.01"
                               value="<?= e($threshold['minimum_stock']) ?>"
                               required>

                    </div>

                </div>

                <div class="modal-footer">

                    <button type="button" class="btn btn-secondary"
                            data-bs-dismiss="modal">
                        Cancel
                    </button>

                    <button type="submit" class="btn btn-success">
                        Update Threshold
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<?php endforeach; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
