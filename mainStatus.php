<?php
session_start();

// ── Auth guard ───────────────────────────────────────────────────────────────
if (!isset($_SESSION['Student_ID'])) {
    header("Location: studentMAIN.html");
    exit();
}

$conn = new mysqli("localhost", "root", "", "utem_accommodation");
if ($conn->connect_error) {
    die("Connection Failed: " . $conn->connect_error);
}

// ── Handle Booking Cancellation (Permanent Removal) ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_booking_id'])) {
    $cancelID   = intval($_POST['cancel_booking_id']);
    $student_id = $_SESSION['Student_ID'];

    $verifySql = "SELECT b.Booking_ID FROM booking b
                  LEFT JOIN payment p ON b.Booking_ID = p.Booking_ID
                  WHERE b.Booking_ID = ?
                    AND b.Student_ID = ?
                    AND LOWER(b.Booking_Status) = 'pending'
                    AND (p.Payment_Status IS NULL OR (LOWER(p.Payment_Status) != 'y' AND LOWER(p.Payment_Status) != 'paid'))";

    $verifyStmt = $conn->prepare($verifySql);
    $verifyStmt->bind_param("is", $cancelID, $student_id);
    $verifyStmt->execute();
    $verifyResult = $verifyStmt->get_result();

    if ($verifyResult->num_rows > 0) {
        $getItems = $conn->prepare("SELECT SUM(Quantity) AS total, Space_ID FROM item WHERE Booking_ID = ? GROUP BY Space_ID");
        $getItems->bind_param("i", $cancelID);
        $getItems->execute();
        $itemsResult = $getItems->get_result();
        while ($itemsRow = $itemsResult->fetch_assoc()) {
            $cancelledQty = (int)$itemsRow['total'];
            $spaceID      = (int)$itemsRow['Space_ID'];

            $restoreSpace = $conn->prepare("UPDATE storespace SET Size = Size + ? WHERE Space_ID = ?");
            $restoreSpace->bind_param("ii", $cancelledQty, $spaceID);
            $restoreSpace->execute();
            $restoreSpace->close();
        }
        $getItems->close();

        $deletePay = $conn->prepare("DELETE FROM payment WHERE Booking_ID = ?");
        $deletePay->bind_param("i", $cancelID);
        $deletePay->execute();
        $deletePay->close();

        $deleteItems = $conn->prepare("DELETE FROM item WHERE Booking_ID = ?");
        $deleteItems->bind_param("i", $cancelID);
        $deleteItems->execute();
        $deleteItems->close();

        $deleteBooking = $conn->prepare("DELETE FROM booking WHERE Booking_ID = ?");
        $deleteBooking->bind_param("i", $cancelID);
        $deleteBooking->execute();
        $deleteBooking->close();

        $sortParam = (isset($_GET['sort']) && $_GET['sort'] === 'old') ? '&sort=old' : '';
        header("Location: mainStatus.php?cancelled=" . $cancelID . $sortParam);
        exit();
    }
    $verifyStmt->close();
}

// ── Sort order & toast state ─────────────────────────────────────────────────
$order            = (isset($_GET['sort']) && $_GET['sort'] === 'old') ? 'ASC' : 'DESC';
$cancelledBooking = isset($_GET['cancelled']) ? (int)$_GET['cancelled'] : 0;

// ── Fetch bookings for the logged-in student only ────────────────────────────
$student_id   = $_SESSION['Student_ID'];
$studentIdEsc = $conn->real_escape_string($student_id);

// ── Kira jumlah barang aktif bagi student ini (had maksimum: 3) ───────────────
$limitSql = "
    SELECT IFNULL(SUM(i.Quantity), 0) AS total_items
    FROM booking b
    JOIN item i ON b.Booking_ID = i.Booking_ID
    WHERE b.Student_ID = '$studentIdEsc'
      AND LOWER(b.Booking_Status) IN ('pending', 'approved')
";
$limitResult      = $conn->query($limitSql);
$limitRow         = $limitResult ? $limitResult->fetch_assoc() : ['total_items' => 0];
$totalActiveItems = (int)$limitRow['total_items'];
$maxItems         = 3;
$isLimitReached   = ($totalActiveItems >= $maxItems);

// ── Ringkasan akaun untuk Profile Popup ──────────────────────────────────────
$profileStatSql = "
    SELECT
        COUNT(DISTINCT b.Booking_ID) AS total_bookings,
        IFNULL(SUM(
            CASE
                WHEN LOWER(b.Booking_Status) IN ('pending', 'approved')
                 AND (p.Payment_Status IS NULL OR LOWER(p.Payment_Status) NOT IN ('y', 'paid'))
                THEN p.Amount
                ELSE 0
            END
        ), 0) AS unpaid_balance
    FROM booking b
    LEFT JOIN payment p ON b.Booking_ID = p.Booking_ID
    WHERE b.Student_ID = '$studentIdEsc'
";
$profileStatRes = $conn->query($profileStatSql);
$profileStats   = $profileStatRes ? $profileStatRes->fetch_assoc() : ['total_bookings' => 0, 'unpaid_balance' => 0];

$totalBookings   = (int)$profileStats['total_bookings'];
$unpaidBalance   = (float)$profileStats['unpaid_balance'];
$studentNameVal  = $_SESSION['Student_Name'] ?? 'Guest';
$studentEmailVal = $_SESSION['Email'] ?? 'Not set';

// Jana initials (contoh: "Aleya Syuhada" -> "AS")
$nameParts = preg_split('/\s+/', trim($studentNameVal));
$initials  = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}
if ($initials === '') $initials = 'U';

$sql = "
    SELECT
        b.Booking_ID,
        b.DropOff_Date,
        b.Pickup_Date,
        b.Booking_Status,
        b.Booking_Priority,
        s.Student_Name,
        rc.Residential_Block,
        IFNULL((SELECT SUM(Quantity) FROM item WHERE Booking_ID = b.Booking_ID), 0) AS TotalItem,
        IFNULL((SELECT SUM(Quantity * Price) FROM item WHERE Booking_ID = b.Booking_ID), 0) AS TotalFee
    FROM booking b
    LEFT JOIN student s              ON b.Student_ID     = s.Student_ID
    LEFT JOIN item i                 ON b.Booking_ID     = i.Booking_ID
    LEFT JOIN storespace ss          ON i.Space_ID       = ss.Space_ID
    LEFT JOIN residential_college rc ON ss.Residential_ID = rc.Residential_ID
    WHERE b.Student_ID = '$studentIdEsc'
    GROUP BY
        b.Booking_ID, b.DropOff_Date, b.Pickup_Date,
        b.Booking_Status, b.Booking_Priority,
        s.Student_Name, rc.Residential_Block
    ORDER BY b.Booking_ID $order
";

$result = $conn->query($sql);

// ── Size guide (ikut size.php) ───────────────────────────────────────────────
$sizeGuide = [
    'Small Bag'      => 'Up to 30 cm',
    'Medium Bag'     => '31 - 50 cm',
    'Big Bag'        => 'Above 50 cm',
    'Small Luggage'  => 'Up to 35 cm',
    'Medium Luggage' => '36 - 60 cm',
    'Large Luggage'  => 'Above 60 cm',
    'Small Box'      => 'Up to 40 cm',
    'Medium Box'     => '41 - 80 cm',
    'Big Box'        => 'Above 80 cm',
    'Bucket/Pail'    => 'Flat rate (no size tier)',
    'Other'          => 'Flat rate (no size tier)',
];

$today = new DateTime('today');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VaulteM - Home</title>
    <link rel="icon" type="image/x-icon" href="vaultemLogo.ico">
    <link rel="stylesheet" href="status.css">
    <link rel="stylesheet" href="mobile.css">
    <style>
        .status-card { position: relative; }

        .small-cancel-btn {
            position: absolute; top: 12px; right: 15px; background: none; border: none;
            color: #dc3545; font-size: 1.4rem; font-weight: bold; line-height: 1;
            cursor: pointer; padding: 0; transition: transform 0.2s ease, color 0.2s ease; z-index: 5;
        }
        .small-cancel-btn:hover { color: #bd2130; transform: scale(1.2); }

        .pay-btn, .receipt-btn {
            border: none; border-radius: 15px; padding: 8px 18px; font-weight: bold;
            cursor: pointer; transition: all 0.25s ease; font-size: 0.9rem;
        }
        .pay-btn { background-color: #4CAF50; color: white; }
        .pay-btn:hover { background-color: #45a049; transform: scale(1.04); }
        .pay-btn.paid { background-color: #808080; cursor: not-allowed; opacity: 0.65; }
        .receipt-btn { background-color: #241253; color: #ffffff; border: 1px solid #6b52c9; }
        .receipt-btn:hover { background-color: #361d78; }

        .status-text { display: inline-block; padding: 4px 12px; border-radius: 12px; font-weight: bold; font-size: 0.85rem; }
        .status-pending  { background-color: #fff3cd; color: #856404; }
        .status-approved { background-color: #d4edda; color: #155724; }
        .status-rejected { background-color: #f8d7da; color: #721c24; }
        .header-main    { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; padding-right: 25px; }
        .header-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .priority-badge {
            background-color: #dc3545; color: white; font-size: 0.75rem;
            padding: 2px 8px; border-radius: 10px; font-weight: bold;
        }
        .countdown-badge {
            font-size: 0.8rem; font-weight: 700; padding: 3px 10px; border-radius: 10px;
            background: #eef2ff; color: #241253; border: 1px solid #c7d2fe;
        }
        .countdown-badge.urgent { background: #fef3c7; color: #92400e; border-color: #f59e0b; }
        .countdown-badge.overdue { background: #fee2e2; color: #991b1b; border-color: #f87171; }

        #profileContainer { position: relative; display: inline-block; cursor: pointer; }
        #userImage { vertical-align: middle; margin-left: 5px; }
        #profileSelect {
            display: none; position: absolute; right: 0; top: 25px;
            background-color: #241253; border: 1px solid #E8E9DE; border-radius: 8px;
            min-width: 130px; z-index: 10;
        }
        #profileSelect.show { display: flex; flex-direction: column; }
        #profileSelect button {
            background: none; border: none; color: #E8E9DE; padding: 10px;
            text-align: left; width: 100%; cursor: pointer; font-size: 0.85rem;
        }
        #profileSelect button:hover { background-color: rgba(232, 233, 222, 0.2); }

        @media (max-width: 768px) {
            .header-main    { flex-direction: column; align-items: flex-start; }
            .header-actions { width: 100%; justify-content: flex-start; }
        }

        .pickup-note { margin-top: 5px; font-size: 0.85rem; color: #dc3545; font-weight: bold; }
        .first-booking-link { color: #209708; font-weight: bold; text-decoration: underline; }

        .status-card          { font-size: 1.1rem; line-height: 1.5; }
        .order-id             { font-size: 1.2rem; }
        .summary-info p       { font-size: 1.1rem; margin: 6px 0; }
        .status-text          { font-size: 1rem; }
        .priority-badge       { font-size: 0.9rem; padding: 3px 10px; }
        .pay-btn, .receipt-btn { font-size: 0.95rem; }
        .pickup-note          { font-size: 1rem; }
        .viewDetailsBtn       { font-size: 1rem; }
        .detailsHeader        { font-size: 1.15rem; }
        #filterBtn            { font-size: 1rem; width: auto; }
        #userName             { font-size: 1.1rem; }
        #profileSelect button { font-size: 1rem; }

        .card-details.open    { max-height: 1000px; }
        .itemRow              { font-size: 1.1rem; margin: 12px 0; }
        .itemInfo             { display: flex; flex-direction: column; gap: 2px; }
        .itemSize             { font-size: 0.95rem; color: #6b7280; }
        .itemQty              { font-weight: bold; }

        .fragile-tag    { background:#e74c3c; color:#fff; padding:2px 8px; border-radius:10px; font-size:0.85rem; font-weight:bold; margin-left:6px; }
        .fragile-notice { background:#fff3cd; border:1px solid #e0c36a; color:#7a5b00; border-radius:12px; padding:12px 16px; margin:12px 0; font-size:1rem; }

        /* ── Status Header + Quota Pill ── */
        .status-title-row {
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 12px; margin-bottom: 4px;
        }
        .quota-pill {
            display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px;
            border-radius: 999px; font-size: 0.95rem; font-weight: 700;
            background: #241253; color: #ffffff; border: 1.5px solid #5b3ec4;
            box-shadow: 0 4px 14px rgba(36, 18, 83, 0.22);
        }
        .quota-pill.is-full {
            background: #9e1b2b; color: #ffffff; border-color: #ff7a8a;
            box-shadow: 0 4px 14px rgba(158, 27, 43, 0.35);
        }
        #booking.is-maxed { opacity: 0.72; cursor: not-allowed; }

        /* ── Toolbar: Status Tabs + Search + Sort ── */
        .toolbar-row {
            display: flex; flex-wrap: wrap; align-items: center;
            justify-content: space-between; gap: 12px; margin-bottom: 18px;
        }
        .status-tabs { display: flex; flex-wrap: wrap; gap: 8px; }
        .status-tab {
            border: 1px solid #d1d5db; background: #ffffff; color: #241253;
            padding: 8px 14px; border-radius: 999px; font-size: 0.92rem;
            font-weight: 600; cursor: pointer; transition: all 0.2s ease;
        }
        .status-tab.active {
            background: #241253; color: #ffffff; border-color: #241253;
        }
        .toolbar-right { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
        .search-input {
            padding: 9px 14px; border-radius: 12px; border: 1px solid #cbd5e1;
            font-size: 0.95rem; min-width: 220px; background: #ffffff; color: #111827;
        }
        .search-input:focus { outline: none; border-color: #241253; }

        /* ── Toast ── */
        .toast-banner {
            position: fixed; top: 22px; right: 22px; z-index: 1200;
            background: #241253; color: #ffffff; border: 1px solid #8b74e8;
            padding: 13px 18px; border-radius: 14px; font-size: 0.96rem;
            box-shadow: 0 14px 35px rgba(0, 0, 0, 0.25);
            display: flex; align-items: center; gap: 12px;
        }
        .toast-banner button {
            background: none; border: none; color: #E8E9DE; font-size: 1.2rem;
            cursor: pointer; line-height: 1;
        }

        /* ── Custom Modals (Limit, Cancel, Receipt, Profile) ── */
        .vault-modal-backdrop {
            position: fixed; inset: 0; background: rgba(15, 7, 36, 0.65);
            backdrop-filter: blur(4px); display: none; align-items: center;
            justify-content: center; padding: 20px; z-index: 1000;
        }
        .vault-modal-backdrop.show { display: flex; }
        .vault-modal-card {
            width: 100%; max-width: 430px; background: #241253; color: #E8E9DE;
            border: 1px solid rgba(232, 233, 222, 0.25); border-radius: 20px;
            padding: 26px 24px 22px; box-shadow: 0 22px 50px rgba(0, 0, 0, 0.45);
            text-align: center; animation: modalPop 0.18s ease-out;
        }
        @keyframes modalPop {
            from { opacity: 0; transform: translateY(8px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        .limit-modal-icon {
            width: 52px; height: 52px; margin: 0 auto 14px; border-radius: 50%;
            background: rgba(220, 53, 69, 0.18); border: 1px solid rgba(220, 53, 69, 0.55);
            color: #ff8a95; font-size: 1.5rem; font-weight: 700;
            display: flex; align-items: center; justify-content: center;
        }
        .vault-modal-card h3 { margin: 0 0 8px; font-size: 1.25rem; color: #ffffff; }
        .vault-modal-card p  { margin: 0 0 18px; font-size: 0.98rem; line-height: 1.5; color: rgba(232, 233, 222, 0.9); }
        .limit-modal-meter   { display: flex; justify-content: center; gap: 8px; margin-bottom: 20px; }
        .limit-slot          { width: 44px; height: 8px; border-radius: 999px; background: rgba(232, 233, 222, 0.2); }
        .limit-slot.filled   { background: #ff6b7a; }
        .modal-actions       { display: flex; gap: 10px; }
        .modal-btn-primary, .modal-btn-secondary, .modal-btn-danger {
            flex: 1; padding: 11px 16px; border: none; border-radius: 12px;
            font-size: 0.96rem; font-weight: 700; cursor: pointer;
        }
        .modal-btn-primary   { background: #E8E9DE; color: #241253; }
        .modal-btn-secondary { background: rgba(232, 233, 222, 0.16); color: #ffffff; }
        .modal-btn-danger    { background: #dc3545; color: #ffffff; }

        .receipt-box {
            text-align: left; background: rgba(255, 255, 255, 0.07);
            border: 1px solid rgba(232, 233, 222, 0.2); border-radius: 14px;
            padding: 14px 16px; margin-bottom: 18px; font-size: 0.95rem;
        }
        .receipt-box div { display: flex; justify-content: space-between; margin: 6px 0; }
        #emptyFilterMsg { text-align: center; padding: 28px; color: #4b5563; font-size: 1.05rem; display: none; }

        /* ── Upgraded Profile Popup ── */
        .profile-modal-card { max-width: 400px; text-align: left; }
        .profile-header { display: flex; align-items: center; gap: 14px; margin-bottom: 18px; }
        .profile-avatar {
            width: 54px; height: 54px; border-radius: 50%;
            background: linear-gradient(135deg, #5b3ec4, #8b74e8);
            color: #ffffff; font-size: 1.25rem; font-weight: 800;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0; border: 2px solid rgba(232, 233, 222, 0.35);
        }
        .profile-meta h3 { margin: 0 0 2px; font-size: 1.15rem; color: #ffffff; }
        .profile-meta span { font-size: 0.88rem; color: rgba(232, 233, 222, 0.78); word-break: break-word; }
        .profile-info-row {
            display: flex; align-items: center; justify-content: space-between;
            background: rgba(255, 255, 255, 0.07); border: 1px solid rgba(232, 233, 222, 0.16);
            border-radius: 12px; padding: 10px 12px; margin-bottom: 14px; font-size: 0.92rem;
        }
        .profile-copy-btn {
            background: rgba(232, 233, 222, 0.16); color: #ffffff;
            border: 1px solid rgba(232, 233, 222, 0.3); border-radius: 8px;
            padding: 4px 10px; font-size: 0.8rem; font-weight: 600; cursor: pointer;
        }
        .profile-copy-btn:hover { background: rgba(232, 233, 222, 0.28); }
        .profile-stats-grid {
            display: grid; grid-template-columns: repeat(3, 1fr);
            gap: 8px; margin-bottom: 18px;
        }
        .profile-stat-box {
            background: rgba(255, 255, 255, 0.06); border: 1px solid rgba(232, 233, 222, 0.14);
            border-radius: 12px; padding: 10px 6px; text-align: center;
        }
        .profile-stat-box strong { display: block; font-size: 1.05rem; color: #ffffff; }
        .profile-stat-box span { font-size: 0.74rem; color: rgba(232, 233, 222, 0.75); }
    </style>
</head>
<body>
<?php if ($cancelledBooking > 0): ?>
<div class="toast-banner" id="toastBanner">
    <span>Booking #<?php echo $cancelledBooking; ?> cancelled &amp; space restored.</span>
    <button type="button" onclick="this.parentElement.remove()" aria-label="Close">&times;</button>
</div>
<?php endif; ?>

<div id="wrapper">

    <div class="leftcontainer">
        <header>
            <h1 onclick="window.location.href='mainStatus.php'" style="cursor:pointer;">VaulteM</h1>
        </header>
        <button type="button" id="booking" class="<?php echo $isLimitReached ? 'is-maxed' : ''; ?>" onclick="handleBookSpace()">Book space</button>
    </div>

    <div class="rightcontainer">
        <div id="userName">
            Welcome,
            <span id="currentName"><?php echo htmlspecialchars($studentNameVal); ?></span>

            <span id="profileContainer">
                <img id="userImage" src="image/user.png" width="20px" height="20px" onclick="profileMenu()">
                <div id="profileSelect">
                    <button onclick="showProfile();">Profile</button>
                    <button onclick="window.location.href='settings.php'">Settings</button>
                    <button onclick="window.location.href='studentverify.php'">Notification</button>
                    <button onclick="showLog();">Logout</button>
                </div>
            </span>
        </div>

        <div class="status-title-row">
            <h1>Status</h1>
            <div class="quota-pill <?php echo $isLimitReached ? 'is-full' : ''; ?>">
                <?php echo $totalActiveItems; ?> / <?php echo $maxItems; ?> items active
            </div>
        </div>

        <div class="toolbar-row">
            <div class="status-tabs" role="tablist" aria-label="Filter by status">
                <button type="button" class="status-tab active" data-status="all">All</button>
                <button type="button" class="status-tab" data-status="pending">Pending</button>
                <button type="button" class="status-tab" data-status="approved">Approved</button>
                <button type="button" class="status-tab" data-status="rejected">Rejected</button>
            </div>

            <div class="toolbar-right">
                <input type="text" id="searchInput" class="search-input" placeholder="Search ID, date, college...">
                <div class="filter-wrapper">
                    <button id="filterBtn" data-order="<?php echo ($order === 'ASC') ? 'old' : 'recent'; ?>">
                        <span id="filterLabel"><?php echo ($order === 'ASC') ? 'Old to Recent' : 'Recent to Old'; ?></span>
                        <span class="arrow">&#9662;</span>
                    </button>
                </div>
            </div>
        </div>

        <?php if ($result && $result->num_rows > 0):
            while ($row = $result->fetch_assoc()):
                $bookingID     = $row['Booking_ID'];
                $bookingStatus = $row['Booking_Status'];
                $isPriority    = ($row['Booking_Priority'] === 'Y');

                $itemStmt = $conn->prepare("SELECT Item_Name, Item_Category, Quantity FROM item WHERE Booking_ID = ?");
                $itemStmt->bind_param("i", $bookingID);
                $itemStmt->execute();
                $itemsList = $itemStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $itemStmt->close();
                $hasFragile = in_array('Fragile', array_column($itemsList, 'Item_Category'), true);

                $payStmt = $conn->prepare("SELECT Payment_Status, Amount FROM payment WHERE Booking_ID = ?");
                $payStmt->bind_param("i", $bookingID);
                $payStmt->execute();
                $paymentRow = $payStmt->get_result()->fetch_assoc();
                $payStmt->close();

                $paymentStatus = isset($paymentRow['Payment_Status']) ? trim(strtolower($paymentRow['Payment_Status'])) : 'pending';
                $totalAmount   = $paymentRow['Amount'] ?? $row['TotalFee'] ?? 0;
                $isPaid        = ($paymentStatus === 'y' || $paymentStatus === 'paid');

                $currentStatusLower = strtolower($bookingStatus);
                $collegeName        = $row['Residential_Block'] ?? 'N/A';
                $dropOffDate        = $row['DropOff_Date'];
                $pickupDate         = $row['Pickup_Date'];
                $totalFeeFormatted  = number_format((float)($row['TotalFee'] ?? 0), 2);

                $countdownLabel = '';
                $countdownClass = '';
                if ($currentStatusLower !== 'rejected' && !empty($dropOffDate)) {
                    $dropObj = DateTime::createFromFormat('Y-m-d', substr($dropOffDate, 0, 10));
                    if ($dropObj) {
                        $diffDays = (int)$today->diff($dropObj)->format('%r%a');
                        if ($diffDays === 0) {
                            $countdownLabel = 'Drop-off Today';
                            $countdownClass = 'urgent';
                        } elseif ($diffDays > 0) {
                            $countdownLabel = 'Drop-off in ' . $diffDays . ($diffDays === 1 ? ' day' : ' days');
                        } else {
                            $countdownLabel = 'Drop-off overdue';
                            $countdownClass = 'overdue';
                        }
                    }
                }
        ?>
        <div class="status-card"
             data-status="<?php echo htmlspecialchars($currentStatusLower); ?>"
             data-search="<?php echo htmlspecialchars(strtolower($bookingID . ' ' . $dropOffDate . ' ' . $pickupDate . ' ' . $collegeName . ' ' . $bookingStatus)); ?>">
            <?php if ($currentStatusLower === 'pending' && !$isPaid): ?>
                <button class="small-cancel-btn" title="Cancel Booking" onclick="openCancelModal(<?php echo (int)$bookingID; ?>)">&times;</button>
            <?php endif; ?>

            <div class="card-header">
                <div class="header-main">
                    <span class="order-id">ID: <?php echo htmlspecialchars($bookingID); ?></span>
                    <?php if ($isPriority): ?>
                        <span class="priority-badge">EMERGENCY</span>
                    <?php endif; ?>
                    <?php if ($countdownLabel !== ''): ?>
                        <span class="countdown-badge <?php echo $countdownClass; ?>"><?php echo htmlspecialchars($countdownLabel); ?></span>
                    <?php endif; ?>
                    <div class="header-actions">
                        <span class="status-text <?php
                            echo $currentStatusLower === 'pending'  ? 'status-pending'  :
                                ($currentStatusLower === 'approved' ? 'status-approved' : 'status-rejected');
                        ?>">
                            <?php echo htmlspecialchars($bookingStatus); ?>
                        </span>

                        <?php if (($currentStatusLower === 'pending' || $currentStatusLower === 'approved') && !$isPaid): ?>
                            <button class="pay-btn"
                                    onclick="redirectToPayment('<?php echo $bookingID; ?>', <?php echo (float)$totalAmount; ?>)">
                                Pay Now
                            </button>
                        <?php elseif ($isPaid): ?>
                            <button class="pay-btn paid" disabled>Paid</button>
                            <button type="button" class="receipt-btn"
                                    data-id="<?php echo htmlspecialchars($bookingID); ?>"
                                    data-college="<?php echo htmlspecialchars($collegeName); ?>"
                                    data-dropoff="<?php echo htmlspecialchars($dropOffDate); ?>"
                                    data-pickup="<?php echo htmlspecialchars($pickupDate); ?>"
                                    data-items="<?php echo htmlspecialchars($row['TotalItem'] ?? '0'); ?>"
                                    data-fee="<?php echo htmlspecialchars($totalFeeFormatted); ?>"
                                    onclick="openReceiptModal(this)">
                                Receipt
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="summary-info">
                <p>Drop-off date : <?php echo htmlspecialchars($dropOffDate); ?></p>
                <p>Pick-up date  : <?php echo htmlspecialchars($pickupDate); ?></p>
                <p>Item quantity : <?php echo htmlspecialchars($row['TotalItem'] ?? '0'); ?></p>
                <p>College       : <?php echo htmlspecialchars($collegeName); ?></p>
                <p>Total fee     : RM <?php echo $totalFeeFormatted; ?></p>
                <?php if ($paymentRow): ?>
                    <p>Payment status: <?php echo $isPaid ? 'Paid' : (($paymentStatus === 'p' || $paymentStatus === 'pending') ? 'Pending Payment (Pay Later)' : 'Unpaid'); ?></p>
                <?php endif; ?>

                <p class="pickup-note">
                    Note: Drop-off and Pick-up time is 8:00 AM - 11:00 AM only
                </p>
            </div>

            <?php if ($hasFragile): ?>
                <div class="fragile-notice">
                    &#9888; <strong>Fragile:</strong> This booking contains fragile items. Please handle with care.
                </div>
            <?php endif; ?>

            <div class="button-container">
                <button class="viewDetailsBtn">
                    <span class="btn-text">View details</span>
                    <span class="btn-arrow">&#9662;</span>
                </button>
            </div>

            <div class="card-details">
                <div class="details-content">
                    <div class="detailsHeader">
                        <span>Item details</span><span>Quantity</span>
                    </div>
                    <?php foreach ($itemsList as $item): ?>
                    <div class="itemRow">
                        <span class="itemInfo">
                            <span class="itemName">
                                <?php echo htmlspecialchars($item['Item_Name']); ?>
                                <?php if ($item['Item_Category'] === 'Fragile'): ?>
                                    <span class="fragile-tag">FRAGILE</span>
                                <?php endif; ?>
                            </span>
                            <span class="itemSize">Size: <?php echo htmlspecialchars($sizeGuide[$item['Item_Name']] ?? 'N/A'); ?></span>
                        </span>
                        <span class="lineSpacer"></span>
                        <span class="itemQty"><?php echo htmlspecialchars($item['Quantity']); ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endwhile; ?>
        <p id="emptyFilterMsg">No bookings match your current filter or search.</p>
        <?php else: ?>
            <p class="no-booking">
                No bookings found. <a href="form.php" class="first-booking-link">Make your first booking!</a>
            </p>
        <?php endif; ?>

    </div>
</div>

<!-- Limit Modal -->
<div id="limitModal" class="vault-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="limitModalTitle">
    <div class="vault-modal-card">
        <div class="limit-modal-icon">!</div>
        <h3 id="limitModalTitle">Booking Limit Reached</h3>
        <p>
            You already have <?php echo $totalActiveItems; ?> of <?php echo $maxItems; ?> items in active bookings. Cancel a pending booking first if you want to add another item.
        </p>
        <div class="limit-modal-meter" aria-hidden="true">
            <?php for ($slot = 1; $slot <= $maxItems; $slot++): ?>
                <span class="limit-slot <?php echo $slot <= $totalActiveItems ? 'filled' : ''; ?>"></span>
            <?php endfor; ?>
        </div>
        <button type="button" class="modal-btn-primary" style="width:100%;" onclick="closeModal('limitModal')">Got it</button>
    </div>
</div>

<!-- Cancel Confirmation Modal -->
<div id="cancelModal" class="vault-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="cancelModalTitle">
    <div class="vault-modal-card">
        <div class="limit-modal-icon">&times;</div>
        <h3 id="cancelModalTitle">Cancel Booking?</h3>
        <p id="cancelModalDesc">Are you sure you want to permanently remove this booking and restore its store space?</p>
        <div class="modal-actions">
            <button type="button" class="modal-btn-secondary" onclick="closeModal('cancelModal')">Keep Booking</button>
            <button type="button" class="modal-btn-danger" onclick="submitCancelBooking()">Yes, Cancel</button>
        </div>
    </div>
</div>

<!-- Receipt Modal -->
<div id="receiptModal" class="vault-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="receiptModalTitle">
    <div class="vault-modal-card">
        <h3 id="receiptModalTitle">Booking Receipt</h3>
        <div class="receipt-box">
            <div><span>Booking ID</span><strong id="rcId">-</strong></div>
            <div><span>College</span><span id="rcCollege">-</span></div>
            <div><span>Drop-off</span><span id="rcDropoff">-</span></div>
            <div><span>Pick-up</span><span id="rcPickup">-</span></div>
            <div><span>Total Items</span><span id="rcItems">-</span></div>
            <div><span>Amount Paid</span><strong id="rcFee">-</strong></div>
        </div>
        <div class="modal-actions">
            <button type="button" class="modal-btn-secondary" onclick="closeModal('receiptModal')">Close</button>
            <button type="button" class="modal-btn-primary" onclick="window.print()">Print</button>
        </div>
    </div>
</div>

<!-- Upgraded Profile Modal -->
<div id="profileModal" class="vault-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="profileModalTitle">
    <div class="vault-modal-card profile-modal-card">
        <div class="profile-header">
            <div class="profile-avatar"><?php echo htmlspecialchars($initials); ?></div>
            <div class="profile-meta">
                <h3 id="profileModalTitle"><?php echo htmlspecialchars($studentNameVal); ?></h3>
                <span><?php echo htmlspecialchars($studentEmailVal); ?></span>
            </div>
        </div>

        <div class="profile-info-row">
            <div>
                <div style="font-size:0.75rem; color:rgba(232,233,222,0.7);">Student ID</div>
                <strong id="profileStudentId"><?php echo htmlspecialchars($student_id); ?></strong>
            </div>
            <button type="button" class="profile-copy-btn" onclick="copyStudentId(this)">Copy</button>
        </div>

        <div class="profile-stats-grid">
            <div class="profile-stat-box">
                <strong><?php echo $totalActiveItems; ?>/<?php echo $maxItems; ?></strong>
                <span>Active Items</span>
            </div>
            <div class="profile-stat-box">
                <strong><?php echo $totalBookings; ?></strong>
                <span>Bookings</span>
            </div>
            <div class="profile-stat-box">
                <strong>RM <?php echo number_format($unpaidBalance, 2); ?></strong>
                <span>Unpaid</span>
            </div>
        </div>

        <div class="modal-actions">
            <button type="button" class="modal-btn-secondary" onclick="closeModal('profileModal')">Close</button>
            <button type="button" class="modal-btn-primary" onclick="window.location.href='settings.php'">Settings</button>
        </div>
    </div>
</div>

<form id="cancelForm" method="POST" action="">
    <input type="hidden" id="cancel_booking_id" name="cancel_booking_id" value="">
</form>

<div id="logoutPopup" class="hidden">
    <div id="logoutText">
        <p>Are you sure you want to logout?</p>
        <div id="logoutButton">
            <button id="yesBTN" onclick="window.location.href='index.php'">Yes</button>
            <button id="noBTN"  onclick="showLog()">No</button>
        </div>
    </div>
</div>

<script>
    const isLimitReached   = <?php echo $isLimitReached ? 'true' : 'false'; ?>;
    const totalActiveItems = <?php echo $totalActiveItems; ?>;
    const maxItems         = <?php echo $maxItems; ?>;
    let pendingCancelId    = null;

    function handleBookSpace() {
        if (isLimitReached) {
            document.getElementById('limitModal').classList.add('show');
        } else {
            window.location.href = 'form.php';
        }
    }

    function openCancelModal(bookingId) {
        pendingCancelId = bookingId;
        document.getElementById('cancelModalDesc').textContent =
            'Are you sure you want to permanently remove Booking #' + bookingId + ' and restore its store space?';
        document.getElementById('cancelModal').classList.add('show');
    }

    function submitCancelBooking() {
        if (!pendingCancelId) return;
        document.getElementById('cancel_booking_id').value = pendingCancelId;
        document.getElementById('cancelForm').submit();
    }

    function openReceiptModal(btn) {
        document.getElementById('rcId').textContent      = '#' + btn.dataset.id;
        document.getElementById('rcCollege').textContent = btn.dataset.college;
        document.getElementById('rcDropoff').textContent = btn.dataset.dropoff;
        document.getElementById('rcPickup').textContent  = btn.dataset.pickup;
        document.getElementById('rcItems').textContent   = btn.dataset.items;
        document.getElementById('rcFee').textContent     = 'RM ' + btn.dataset.fee;
        document.getElementById('receiptModal').classList.add('show');
    }

    function closeModal(id) {
        document.getElementById(id).classList.remove('show');
    }

    document.querySelectorAll('.vault-modal-backdrop').forEach(function(backdrop) {
        backdrop.addEventListener('click', function(e) {
            if (e.target === backdrop) backdrop.classList.remove('show');
        });
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.vault-modal-backdrop.show').forEach(function(m) {
                m.classList.remove('show');
            });
        }
    });

    let activeTab = 'all';
    const searchInput = document.getElementById('searchInput');
    const emptyMsg    = document.getElementById('emptyFilterMsg');

    function applyCardFilters() {
        const q = (searchInput ? searchInput.value : '').trim().toLowerCase();
        let visibleCount = 0;

        document.querySelectorAll('.status-card').forEach(function(card) {
            const statusMatch = (activeTab === 'all' || card.dataset.status === activeTab);
            const searchMatch = (q === '' || (card.dataset.search || '').includes(q));
            const show = statusMatch && searchMatch;
            card.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });

        if (emptyMsg) {
            emptyMsg.style.display = (visibleCount === 0) ? 'block' : 'none';
        }
    }

    document.querySelectorAll('.status-tab').forEach(function(tab) {
        tab.addEventListener('click', function() {
            document.querySelectorAll('.status-tab').forEach(t => t.classList.remove('active'));
            tab.classList.add('active');
            activeTab = tab.dataset.status;
            applyCardFilters();
        });
    });

    if (searchInput) {
        searchInput.addEventListener('input', applyCardFilters);
    }

    const toast = document.getElementById('toastBanner');
    if (toast) {
        setTimeout(() => toast.remove(), 4500);
    }

    function profileMenu() { document.getElementById('profileSelect').classList.toggle('show'); }

    function showProfile() {
        document.getElementById('profileSelect').classList.remove('show');
        document.getElementById('profileModal').classList.add('show');
    }

    function copyStudentId(btn) {
        const idText = document.getElementById('profileStudentId').textContent.trim();
        if (navigator.clipboard) {
            navigator.clipboard.writeText(idText).then(() => {
                btn.textContent = 'Copied!';
                setTimeout(() => btn.textContent = 'Copy', 1500);
            });
        }
    }

    function showLog() { document.getElementById('logoutPopup').classList.toggle('hidden'); }

    function redirectToPayment(bookingId, amount) {
        window.location.href = 'payment.php?booking_id=' + bookingId + '&amount=' + amount;
    }

    const filterBtn = document.getElementById('filterBtn');
    filterBtn.addEventListener('click', function() {
        let current = filterBtn.getAttribute('data-order');
        window.location.href = 'mainStatus.php?sort=' + (current === 'recent' ? 'old' : 'recent');
    });

    document.querySelectorAll('.viewDetailsBtn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            let card  = btn.closest('.status-card');
            let panel = card.querySelector('.card-details');
            let text  = btn.querySelector('.btn-text');
            if (panel) {
                panel.classList.toggle('open');
                btn.classList.toggle('active');
                text.textContent = panel.classList.contains('open') ? 'Hide details' : 'View details';
            }
        });
    });
</script>
</body>
</html>
<?php $conn->close(); ?>