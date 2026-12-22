<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);          // jangan tunjuk error PHP kepada user
date_default_timezone_set('Asia/Kuala_Lumpur');

session_start();

// ───────────────────────── TETAPAN ─────────────────────────
const EMERGENCY_FEE = 5.00;   // tukar jadi 10.00 kalau nak RM10
const MAX_ITEMS     = 3;

// Katalog barang: nama field => [nama, saiz, harga]
$catalog = [
    'bigBagQty'    => ['Big Bag',        'L', 7.00],
    'medBagQty'    => ['Medium Bag',     'M', 5.00],
    'smallBagQty'  => ['Small Bag',      'S', 3.00],
    'largeLugQty'  => ['Large Luggage',  'L', 10.00],
    'medLugQty'    => ['Medium Luggage', 'M', 8.00],
    'smallLugQty'  => ['Small Luggage',  'S', 6.00],
    'bigBoxQty'    => ['Big Box',        'L', 5.00],
    'medBoxQty'    => ['Medium Box',     'M', 3.00],
    'smallBoxQty'  => ['Small Box',      'S', 2.00],
    'bucketQty'    => ['Bucket/Pail',    'M', 3.00],
    'otherQty'     => ['Other',          'M', 5.00],
];

// Kumpulan dropdown dalam borang
$groups = [
    'Bag'     => ['bagDropdown',     ['bigBagQty', 'medBagQty', 'smallBagQty']],
    'Luggage' => ['luggageDropdown', ['largeLugQty', 'medLugQty', 'smallLugQty']],
    'Box'     => ['boxDropdown',     ['bigBoxQty', 'medBoxQty', 'smallBoxQty']],
];

// ───────────────────────── DATABASE ─────────────────────────
$conn = mysqli_connect('localhost', 'root', '', 'utem_accommodation');
if (!$conn) {
    die("Connection failed. Please try again later.");
}
mysqli_set_charset($conn, 'utf8mb4');

// ───────────────────────── LOGIN CHECK ─────────────────────────
if (empty($_SESSION['Student_ID'])) {
    header("Location: login.php");
    exit();
}
$student_id = $_SESSION['Student_ID'];

// Jantina pelajar
$stmt = mysqli_prepare($conn, "SELECT Gender FROM student WHERE Student_ID = ?");
mysqli_stmt_bind_param($stmt, "s", $student_id);
mysqli_stmt_execute($stmt);
mysqli_stmt_bind_result($stmt, $studentGender);
if (!mysqli_stmt_fetch($stmt)) {
    mysqli_stmt_close($stmt);
    die("No student record found. Please log in again.");
}
mysqli_stmt_close($stmt);

// Sudah ada booking aktif? (satu pelajar satu booking aktif)
$stmt = mysqli_prepare($conn, "
    SELECT COUNT(*) FROM booking
    WHERE Student_ID = ?
    AND LOWER(Booking_Status) NOT IN ('rejected','collected','cancelled_unpaid','cancelled','waived','settled')
");
mysqli_stmt_bind_param($stmt, "s", $student_id);
mysqli_stmt_execute($stmt);
mysqli_stmt_bind_result($stmt, $activeCount);
mysqli_stmt_fetch($stmt);
mysqli_stmt_close($stmt);
if ($activeCount > 0) {
    header("Location: mainStatus.php?msg=already_booked");
    exit();
}

// Tempoh booking (booking window) yang sedang dibuka
$activeWindows = [];
$res = mysqli_query($conn, "
    SELECT window_id, label, start_date, end_date FROM booking_window
    WHERE start_date <= CURDATE() AND end_date >= CURDATE()
    ORDER BY start_date ASC
");
while ($row = mysqli_fetch_assoc($res)) {
    $activeWindows[] = $row;
}
$bookingOpen = !empty($activeWindows);

$upcomingWindows = [];
$res = mysqli_query($conn, "
    SELECT label, start_date, end_date FROM booking_window
    WHERE start_date > CURDATE() ORDER BY start_date ASC LIMIT 3
");
while ($row = mysqli_fetch_assoc($res)) {
    $upcomingWindows[] = $row;
}

function dateInWindow($conn, $d)
{
    $s = mysqli_prepare($conn, "SELECT 1 FROM booking_window WHERE start_date <= ? AND end_date >= ? LIMIT 1");
    mysqli_stmt_bind_param($s, "ss", $d, $d);
    mysqli_stmt_execute($s);
    mysqli_stmt_store_result($s);
    $ok = mysqli_stmt_num_rows($s) > 0;
    mysqli_stmt_close($s);
    return $ok;
}

function validDate($d)
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

// ───────────────────────── PROSES BOOKING ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!$bookingOpen) {
        die("Booking is currently closed.");
    }

    $residential_id  = (int)($_POST['residentialCollege'] ?? 0);
    $dropOffDate     = $_POST['dropOffDate'] ?? '';
    $pickupDate      = $_POST['pickupDate'] ?? '';
    $bookingPriority = isset($_POST['emergency']) ? 'Y' : 'N';
    $itemCategory    = isset($_POST['fragile']) ? 'Fragile' : 'Storage';
    $paymentStatus   = 'N';

    // Kira jumlah barang & harga di server (bukan percaya browser)
    $qty = [];
    $totalItems = 0;
    $totalPrice = 0.0;
    foreach ($catalog as $field => $info) {
        $q = max(0, (int)($_POST[$field] ?? 0));
        $qty[$field] = $q;
        $totalItems += $q;
        $totalPrice += $q * $info[2];
    }
    if ($bookingPriority === 'Y') {
        $totalPrice += EMERGENCY_FEE;
    }

    if ($totalItems <= 0) {
        die("No items were submitted for this booking.");
    }
    if ($totalItems > MAX_ITEMS) {
        die("Booking limit exceeded. Maximum " . MAX_ITEMS . " items per booking.");
    }
    if ($residential_id <= 0) {
        die("Please select a residential college.");
    }

    // Semak tarikh
    $today = date('Y-m-d');
    if (!validDate($dropOffDate) || !validDate($pickupDate)) {
        die("Invalid date format.");
    }
    if ($dropOffDate < $today || $pickupDate <= $dropOffDate) {
        die("Invalid booking dates. Pick-up must be after drop-off.");
    }
    if ($dropOffDate === $today && date('H:i:s') > '11:00:00') {
        die("Today's drop-off window (8:00 AM - 11:00 AM) has closed. Please choose a later date.");
    }
    if (!dateInWindow($conn, $dropOffDate) || !dateInWindow($conn, $pickupDate)) {
        die("Selected dates are outside the allowed booking period.");
    }

    // Kolej mesti sepadan dengan jantina pelajar
    $stmt = mysqli_prepare($conn, "
        SELECT ss.Space_ID, ss.Size
        FROM storespace ss
        JOIN residential_college rc ON rc.Residential_ID = ss.Residential_ID
        WHERE ss.Residential_ID = ? AND rc.Gender_Type = ?
        LIMIT 1
    ");
    mysqli_stmt_bind_param($stmt, "is", $residential_id, $studentGender);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $space_id, $availableSpace);
    if (!mysqli_stmt_fetch($stmt)) {
        mysqli_stmt_close($stmt);
        die("Invalid residential college selection.");
    }
    mysqli_stmt_close($stmt);

    if ($totalItems > $availableSpace) {
        die("Insufficient storage capacity.");
    }

    // Staff: ambil staff pertama yang wujud
    $r = mysqli_query($conn, "SELECT MIN(Staff_ID) AS s FROM staff");
    $staff_id = (int)mysqli_fetch_assoc($r)['s'];
    if ($staff_id <= 0) {
        die("No staff available. Please contact admin.");
    }

    mysqli_begin_transaction($conn);

    try {
        // 1) Booking
        $stmt = mysqli_prepare($conn, "
            INSERT INTO booking
            (Booking_Date, DropOff_Date, Pickup_Date, Booking_Status, Booking_Priority, Staff_ID, Student_ID)
            VALUES (?, ?, ?, 'Pending', ?, ?, ?)
        ");
        mysqli_stmt_bind_param($stmt, "ssssis", $today, $dropOffDate, $pickupDate, $bookingPriority, $staff_id, $student_id);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception("Could not save booking.");
        }
        $booking_id = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        // 2) Tolak ruang simpanan (atomik: gagal kalau tak cukup)
        $stmt = mysqli_prepare($conn, "UPDATE storespace SET Size = Size - ? WHERE Space_ID = ? AND Size >= ?");
        mysqli_stmt_bind_param($stmt, "iii", $totalItems, $space_id, $totalItems);
        mysqli_stmt_execute($stmt);
        if (mysqli_stmt_affected_rows($stmt) !== 1) {
            throw new Exception("Insufficient storage capacity.");
        }
        mysqli_stmt_close($stmt);

        // 3) Payment
        $stmt = mysqli_prepare($conn, "
            INSERT INTO payment (Payment_Method, Payment_Status, Payment_Date, Amount, Booking_ID)
            VALUES ('Online', ?, CURDATE(), ?, ?)
        ");
        mysqli_stmt_bind_param($stmt, "sdi", $paymentStatus, $totalPrice, $booking_id);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception("Could not save payment.");
        }
        mysqli_stmt_close($stmt);

        // 4) Item (harga sebenar + kategori Fragile/Storage)
        $stmt = mysqli_prepare($conn, "
            INSERT INTO item (Item_Name, Item_Category, Item_Size, Quantity, Price, Space_ID, Booking_ID)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($catalog as $field => $info) {
            if ($qty[$field] > 0) {
                $itemName  = $info[0];
                $itemSize  = $info[1];
                $itemQty   = $qty[$field];
                $itemPrice = $info[2];
                mysqli_stmt_bind_param($stmt, "sssidii", $itemName, $itemCategory, $itemSize, $itemQty, $itemPrice, $space_id, $booking_id);
                if (!mysqli_stmt_execute($stmt)) {
                    throw new Exception("Could not save items.");
                }
            }
        }
        mysqli_stmt_close($stmt);

        mysqli_commit($conn);

    } catch (Exception $e) {
        mysqli_rollback($conn);
        die("Booking failed: " . htmlspecialchars($e->getMessage()));
    }

    mysqli_close($conn);

    $amount = number_format($totalPrice, 2, '.', '');
    echo "<h2>Booking Successful!</h2>";
    echo "<p>Your booking has been confirmed. Redirecting to payment...</p>";
    echo "<meta http-equiv='refresh' content='3;URL=payment.php?booking_id=" . (int)$booking_id . "&amount=" . $amount . "'>";
    exit();
}

// ───────────────────────── DATA UNTUK PAPARAN ─────────────────────────
$colStmt = mysqli_prepare($conn, "
    SELECT rc.Residential_ID, rc.Residential_Block,
           COALESCE(ss.Size, 0) AS Available_Space
    FROM residential_college rc
    LEFT JOIN storespace ss ON rc.Residential_ID = ss.Residential_ID
    WHERE rc.Gender_Type = ?
");
mysqli_stmt_bind_param($colStmt, "s", $studentGender);
mysqli_stmt_execute($colStmt);
$collegeResult = mysqli_stmt_get_result($colStmt);
if (!$collegeResult) {
    die("Could not load colleges.");
}

$jsPrices = [];
foreach ($catalog as $field => $info) {
    $jsPrices[$field] = $info[2];
}
$jsWindows = array_map(function ($w) {
    return ['start' => $w['start_date'], 'end' => $w['end_date']];
}, $activeWindows);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>VaulteM - Booking Form</title>
<link rel="icon" type="image/x-icon" href="vaultemLogo.ico">
<link rel="stylesheet" href="mobile.css" type="text/css">
<style>
*, *::before, *::after {
    font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    box-sizing: border-box;
}
body {
    background-color: #E8E9DE;
    color: #241253;
    margin: 0;
    padding: 28px 44px 150px 44px;
    line-height: 1.5;
}
.leftContainer {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 56px;
    flex-wrap: wrap;
    max-width: 1380px;
    margin: 0 auto;
}
#formLayout {
    color: #241253;
    flex: 1.3;
    min-width: 480px;
}
h1 {
    font-size: 2.1rem;
    font-weight: 800;
    letter-spacing: -0.02em;
    margin: 0 0 22px 0;
    color: #241253;
}
h3 {
    font-size: 1.05rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #4a3a78;
    margin: 0 0 16px 0;
}
h2 {
    color: #241253;
    font-size: 1.05rem;
    font-weight: 700;
    margin: 0 0 10px 0;
}

/* Kolej Grid */
.collegeGrid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 14px;
    margin-bottom: 36px;
}
.collegeCard {
    background-color: #241253;
    color: #ffffff;
    border-radius: 20px;
    padding: 20px 14px;
    text-align: center;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    align-items: center;
    min-height: 158px;
    border: 2px solid transparent;
    box-shadow: 0 8px 20px rgba(36, 18, 83, 0.12);
    transition: transform 0.18s ease, border-color 0.18s ease;
}
.collegeCard:hover {
    transform: translateY(-2px);
}
.collegeCard.is-selected {
    border-color: #4CAF50;
    box-shadow: 0 10px 24px rgba(76, 175, 80, 0.25);
}
.collegeCard h3 {
    margin: 0;
    font-size: 1.2rem;
    font-weight: 700;
    text-transform: none;
    letter-spacing: 0;
    color: #ffffff;
    line-height: 1.3;
}
.collegeCard p {
    margin: 10px 0 12px;
    font-size: 0.92rem;
    color: #d7d1e8;
    font-variant-numeric: tabular-nums;
}
.selectBtn {
    background-color: #ffffff;
    color: #241253;
    border: none;
    border-radius: 999px;
    padding: 8px 18px;
    font-weight: 700;
    cursor: pointer;
    font-size: 0.88rem;
    width: 85%;
    transition: background-color 0.18s ease, color 0.18s ease;
}
.selectBtn:hover:not(:disabled) {
    background-color: #f3f0ff;
}
.selectBtn:disabled, .selectBtn.full {
    background-color: #6b657d !important;
    color: #d0ccd9 !important;
    cursor: not-allowed !important;
}
.selectCollege {
    background-color: #4CAF50 !important;
    color: #ffffff !important;
}

/* Tarikh */
.dateContainer {
    display: flex;
    gap: 28px;
    align-items: flex-start;
    margin-top: 12px;
    flex-wrap: wrap;
}
.dateSection {
    flex: 1;
    min-width: 210px;
}
.dateSection input[type="date"] {
    background-color: #241253;
    color: #ffffff;
    border: 2px solid transparent;
    border-radius: 16px;
    padding: 12px 16px;
    font-size: 0.98rem;
    font-weight: 600;
    width: 100%;
    max-width: 260px;
    cursor: pointer;
}
.dateSection input[type="date"]:focus {
    outline: none;
    border-color: #7c62db;
}
.dateSection input[type="date"]::-webkit-calendar-picker-indicator {
    cursor: pointer;
    filter: invert(1);
}
.dateHint {
    margin-top: 16px;
    font-size: 0.9rem;
    color: #9e1b2b;
    font-weight: 600;
}

/* Item Details */
#itemDetailsContainer {
    flex: 1;
    min-width: 390px;
    color: #241253;
    margin-top: 56px;
    background: rgba(255, 255, 255, 0.55);
    border: 1px solid rgba(36, 18, 83, 0.12);
    border-radius: 24px;
    padding: 26px;
}
.detailsHeader {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 14px;
    font-weight: 800;
    font-size: 1.25rem;
}
.quotaBadge {
    background: #241253;
    color: #ffffff;
    font-size: 0.85rem;
    font-weight: 700;
    padding: 5px 12px;
    border-radius: 999px;
    font-variant-numeric: tabular-nums;
}
.quotaBadge.is-full {
    background: #9e1b2b;
}
.itemRow {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 16px 0;
    border-bottom: 1px solid rgba(36, 18, 83, 0.1);
    font-size: 1.05rem;
}
.itemRow:last-of-type {
    border-bottom: none;
}
.itemLeft {
    display: flex;
    flex-direction: column;
    gap: 4px;
    width: 66%;
}
.itemLeft > span:first-child {
    font-weight: 700;
}
.itemPrice {
    font-size: 0.9rem;
    color: #5d517a;
    font-variant-numeric: tabular-nums;
}
.bagDropdown {
    background-color: #241253;
    border-radius: 16px;
    padding: 0 18px;
    width: 100%;
    max-height: 0;
    opacity: 0;
    overflow: hidden;
    transition: all 0.3s ease;
}
.bagDropdown.show {
    padding: 14px 18px;
    max-height: 500px;
    opacity: 1;
    margin-top: 10px;
}
.bagOption {
    display: flex;
    font-size: 0.94rem;
    justify-content: space-between;
    align-items: center;
    color: #ffffff;
    margin-bottom: 12px;
    gap: 12px;
}
.bagOption:last-child {
    margin-bottom: 0;
}
.bagOption input[type="number"] {
    width: 72px;
    border: none;
    border-radius: 12px;
    padding: 6px 10px;
    text-align: center;
    font-weight: 700;
    background-color: #E8E9DE;
    color: #241253;
    font-variant-numeric: tabular-nums;
}
#bucketQty, #otherQty {
    border-radius: 14px;
    border: 1.5px solid #241253;
    width: 110px;
    padding: 9px 10px;
    background-color: #ffffff;
    color: #241253;
    text-align: center;
    font-size: 1rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}
input[type="number"]:focus {
    outline: none;
    box-shadow: 0 0 0 3px rgba(124, 98, 219, 0.35);
}
.chooseBtn {
    background-color: #241253;
    border: none;
    border-radius: 999px;
    color: #ffffff;
    font-size: 0.92rem;
    font-weight: 600;
    cursor: pointer;
    padding: 9px 20px;
    min-width: 112px;
    transition: background-color 0.18s ease;
}
.chooseBtn:hover {
    background-color: #381e7d;
}
.fragileBox {
    display: flex;
    gap: 12px;
    align-items: center;
    cursor: pointer;
    background: #fff3cd;
    border: 1px solid #e0c36a;
    border-radius: 16px;
    padding: 13px 16px;
    font-size: 0.96rem;
    font-weight: 500;
    margin: 18px 0 18px;
}
.fragileBox input {
    width: 18px;
    height: 18px;
    accent-color: #241253;
}
.sizeGuideBtn {
    background-color: #241253;
    color: #ffffff;
    border: none;
    border-radius: 999px;
    padding: 10px 22px;
    font-size: 0.94rem;
    font-weight: 600;
    cursor: pointer;
}
.sizeGuideBtn:hover {
    background-color: #381e7d;
}

/* Footer */
.feeFooter {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    background-color: #241253;
    color: #ffffff;
    border-top-left-radius: 28px;
    border-top-right-radius: 28px;
    padding: 20px 52px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    z-index: 20;
    box-shadow: 0 -10px 30px rgba(15, 7, 36, 0.22);
}
.feeText {
    font-size: 1.65rem;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
}
.priceAmt {
    margin-left: 10px;
    color: #d8cfff;
}
.rightFooterSection {
    display: flex;
    align-items: center;
    gap: 18px;
}
.emergencySection {
    display: flex;
    align-items: center;
    background-color: rgba(255,255,255,0.12);
    padding: 9px 20px;
    border-radius: 999px;
    gap: 8px;
}
.emergencySection label {
    display: flex;
    align-items: center;
    gap: 8px;
    cursor: pointer;
    font-size: 1rem;
    font-weight: 600;
}
.emergencySection input {
    width: 18px;
    height: 18px;
    accent-color: #ff6b7a;
}
.emergencyNote {
    font-size: 0.88rem;
    color: #ff9aa5;
    font-weight: 700;
}
.submitBtn, #backBtn {
    border: none;
    border-radius: 999px;
    padding: 12px 30px;
    font-size: 1rem;
    font-weight: 700;
    cursor: pointer;
    transition: transform 0.15s ease, opacity 0.15s ease;
}
.submitBtn:hover, #backBtn:hover {
    transform: translateY(-1px);
}
.submitBtn {
    background-color: #E8E9DE;
    color: #241253;
}
#backBtn {
    background-color: #c94444;
    color: #ffffff;
}

.closedBox {
    max-width: 560px;
    margin: 80px auto;
    background: #241253;
    color: #E8E9DE;
    border-radius: 22px;
    padding: 35px;
    box-shadow: 0 18px 40px rgba(36, 18, 83, 0.2);
}
.closedBox a {
    display: inline-block;
    background: #E8E9DE;
    color: #241253;
    padding: 12px 26px;
    border-radius: 999px;
    font-weight: 700;
    text-decoration: none;
    margin-top: 15px;
}

@media (max-width: 1024px) {
    body { padding: 20px 18px 200px; }
    .leftContainer { flex-direction: column; gap: 24px; }
    #formLayout, #itemDetailsContainer { width: 100%; min-width: unset; margin-top: 0; }
    .collegeGrid { grid-template-columns: repeat(2, 1fr); }
    .feeFooter { padding: 15px 20px; flex-wrap: wrap; gap: 14px; }
    .rightFooterSection { flex-wrap: wrap; gap: 10px; }
}
</style>
</head>
<body>

<?php if (!$bookingOpen): ?>

<div class="closedBox">
    <h2 style="color:#E8E9DE;">Booking Unavailable</h2>
    <p>Student bookings are currently closed. The form is only available during periods set by staff.</p>
    <?php foreach ($upcomingWindows as $uw): ?>
        <p>
            <strong><?php echo htmlspecialchars($uw['label']); ?></strong><br>
            <?php echo date('d M Y', strtotime($uw['start_date'])); ?> -
            <?php echo date('d M Y', strtotime($uw['end_date'])); ?>
        </p>
    <?php endforeach; ?>
    <a href="mainStatus.php">Back to Dashboard</a>
</div>

<?php else: ?>

<form id="bookingForm" method="POST" action="<?php echo htmlspecialchars($_SERVER['PHP_SELF']); ?>" onsubmit="return submitBooking()">

<div class="leftContainer">

<div id="formLayout">
    <h1>Booking Form</h1>
    <h3>Residential College</h3>

    <div class="collegeGrid">
    <?php if (mysqli_num_rows($collegeResult) > 0): ?>
        <?php while ($college = mysqli_fetch_assoc($collegeResult)): ?>
        <div class="collegeCard" data-space="<?php echo (int)$college['Available_Space']; ?>">
            <h3><?php echo htmlspecialchars($college['Residential_Block']); ?></h3>
            <p>Space : <span><?php echo (int)$college['Available_Space']; ?></span> unit</p>
            <button type="button" class="selectBtn"
                    data-id="<?php echo (int)$college['Residential_ID']; ?>">Select</button>
        </div>
        <?php endwhile; ?>
    <?php else: ?>
        <p style="color:red;">No residential colleges available.</p>
    <?php endif; ?>
    </div>

    <input type="hidden" id="residentialCollege" name="residentialCollege">

    <div class="dateContainer">
        <div class="dateSection">
            <h2>Drop-off Date</h2>
            <input type="date" id="dropOffDatePicker" required>
        </div>
        <div class="dateSection">
            <h2>Pickup Date</h2>
            <input type="date" id="pickupDatePicker" required>
        </div>
    </div>
    <p class="dateHint">Note: Drop-off and Pick-up window is 8:00 AM - 11:00 AM only.</p>
</div>

<div id="itemDetailsContainer">
    <div class="detailsHeader">
        <span>Item details</span>
        <span class="quotaBadge" id="quotaBadge">0 / <?php echo MAX_ITEMS; ?> items</span>
    </div>

    <p id="itemLimitReminder" style="color:#9e1b2b;font-size:0.92rem;font-weight:600;margin:0 0 14px 0;">
        * Maximum <?php echo MAX_ITEMS; ?> items per booking.
    </p>

    <?php foreach ($groups as $groupName => $g): ?>
    <div class="itemRow">
        <div class="itemLeft">
            <span><?php echo $groupName; ?></span>
            <span class="itemPrice">
                <?php
                $parts = [];
                foreach ($g[1] as $f) {
                    $parts[] = $catalog[$f][0] . ' RM' . (int)$catalog[$f][2];
                }
                echo htmlspecialchars(implode(' | ', $parts));
                ?>
            </span>
            <div class="bagDropdown" id="<?php echo $g[0]; ?>">
                <?php foreach ($g[1] as $f): ?>
                <div class="bagOption">
                    <span><?php echo htmlspecialchars($catalog[$f][0]); ?> RM<?php echo number_format($catalog[$f][2], 2); ?></span>
                    <input type="number" id="<?php echo $f; ?>" name="<?php echo $f; ?>"
                           value="0" min="0" max="<?php echo MAX_ITEMS; ?>"
                           oninput="calculateTotal(); checkItemLimit()">
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <button type="button" class="chooseBtn" data-target="<?php echo $g[0]; ?>">Choose &#9660;</button>
    </div>
    <?php endforeach; ?>

    <div class="itemRow">
        <div class="itemLeft">
            <span>Bucket/Pail</span>
            <span class="itemPrice">RM<?php echo number_format($catalog['bucketQty'][2], 2); ?> / item</span>
        </div>
        <input id="bucketQty" type="number" name="bucketQty" min="0" max="<?php echo MAX_ITEMS; ?>" value="0"
               oninput="calculateTotal(); checkItemLimit()">
    </div>

    <div class="itemRow">
        <div class="itemLeft">
            <span>Others</span>
            <span class="itemPrice">RM<?php echo number_format($catalog['otherQty'][2], 2); ?> / item</span>
        </div>
        <input id="otherQty" type="number" name="otherQty" min="0" max="<?php echo MAX_ITEMS; ?>" value="0"
               oninput="calculateTotal(); checkItemLimit()">
    </div>

    <label class="fragileBox">
        <input type="checkbox" name="fragile" value="1">
        <span>My items contain fragile items (handle with care)</span>
    </label>

    <div style="text-align:right;">
        <button type="button" class="sizeGuideBtn" onclick="window.open('size.php', '_blank')">View size guide &#8594;</button>
    </div>

    <input type="hidden" id="dropOffDate" name="dropOffDate">
    <input type="hidden" id="pickupDate" name="pickupDate">
    <input type="hidden" id="emergency" name="emergency">
</div>

</div>

<div class="feeFooter">
    <div class="feeText">
        Total Fee RM <span class="priceAmt" id="totalPrice">0.00</span>
    </div>
    <div class="rightFooterSection">
        <div class="emergencySection">
            <label>
                <input type="checkbox" id="emergencyCheckbox" onchange="calculateTotal()">
                <span>Emergency</span>
            </label>
            <span class="emergencyNote">(+ RM<?php echo (int)EMERGENCY_FEE; ?>)</span>
        </div>
        <button type="button" id="backBtn" onclick="window.location.href='mainStatus.php'">Cancel</button>
        <button type="submit" class="submitBtn">Submit</button>
    </div>
</div>

</form>

<script>
const PRICES        = <?php echo json_encode($jsPrices); ?>;
const WINDOWS       = <?php echo json_encode($jsWindows); ?>;
const EMERGENCY_FEE = <?php echo json_encode(EMERGENCY_FEE); ?>;
const MAX_ITEMS     = <?php echo (int)MAX_ITEMS; ?>;
const FIELDS        = Object.keys(PRICES);

let collegeSpaces = {};
let selectedCollegeName = "";

const pad = n => String(n).padStart(2, '0');
const fmtDate = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());

function addDays(str, n) {
    const d = new Date(str + 'T00:00:00');
    d.setDate(d.getDate() + n);
    return fmtDate(d);
}

function isDateAllowed(s) {
    return WINDOWS.some(w => s >= w.start && s <= w.end);
}

function totalItems() {
    return FIELDS.reduce((sum, id) => sum + (parseInt(document.getElementById(id).value) || 0), 0);
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.collegeCard').forEach(function (card) {
        const name  = card.querySelector('h3').textContent.trim();
        const space = parseInt(card.getAttribute('data-space')) || 0;
        const btn   = card.querySelector('.selectBtn');
        collegeSpaces[name] = space;

        if (space <= 0) {
            btn.textContent = "Full";
            btn.disabled = true;
            btn.classList.add('full');
        }

        btn.addEventListener('click', function () {
            selectCollege(btn, name, btn.getAttribute('data-id'));
        });
    });

    initDates();
    initDropdowns();
    checkItemLimit();
});

function selectCollege(button, collegeName, collegeId) {
    if ((collegeSpaces[collegeName] ?? 0) <= 0) return;

    document.querySelectorAll('.collegeCard').forEach(c => c.classList.remove('is-selected'));
    document.querySelectorAll('.selectBtn').forEach(btn => {
        if (!btn.classList.contains('full')) {
            btn.textContent = "Select";
            btn.classList.remove('selectCollege');
        }
    });

    button.textContent = "Selected";
    button.classList.add('selectCollege');
    button.closest('.collegeCard').classList.add('is-selected');
    selectedCollegeName = collegeName;
    document.getElementById('residentialCollege').value = collegeId;
}

function initDates() {
    const drop   = document.getElementById('dropOffDatePicker');
    const pickup = document.getElementById('pickupDatePicker');
    const now    = new Date();

    const pastEleven = now.getHours() > 11 ||
        (now.getHours() === 11 && (now.getMinutes() > 0 || now.getSeconds() > 0));

    const start = new Date(now);
    if (pastEleven) start.setDate(start.getDate() + 1);
    let min = fmtDate(start);

    let winMin = null, winMax = null;
    WINDOWS.forEach(w => {
        if (!winMin || w.start < winMin) winMin = w.start;
        if (!winMax || w.end   > winMax) winMax = w.end;
    });
    if (winMin && winMin > min) min = winMin;

    drop.min = min;
    drop.max = winMax;
    pickup.min = addDays(min, 1);
    pickup.max = winMax;

    drop.addEventListener('change', function () {
        if (this.value) {
            pickup.min = addDays(this.value, 1);
            if (pickup.value && pickup.value <= this.value) pickup.value = '';
        }
    });
}

function initDropdowns() {
    document.querySelectorAll('.chooseBtn').forEach(button => {
        button.addEventListener('click', function () {
            const dd = document.getElementById(this.getAttribute('data-target'));
            if (dd.classList.contains('show')) {
                dd.classList.remove('show');
                this.innerHTML = 'Choose &#9660;';
            } else {
                dd.classList.add('show');
                this.innerHTML = 'Close &#9650;';
            }
        });
    });
}

function checkItemLimit() {
    FIELDS.forEach(id => {
        const el  = document.getElementById(id);
        const val = parseInt(el.value) || 0;
        const others = totalItems() - val;
        if (val < 0) el.value = 0;
        if (others + val > MAX_ITEMS) el.value = Math.max(0, MAX_ITEMS - others);
    });

    const currentTotal = totalItems();
    const limitReached = currentTotal >= MAX_ITEMS;

    const badge = document.getElementById('quotaBadge');
    badge.textContent = currentTotal + ' / ' + MAX_ITEMS + ' items';
    badge.classList.toggle('is-full', limitReached);

    const reminder = document.getElementById('itemLimitReminder');
    reminder.style.color = limitReached ? '#9e1b2b' : '#5d517a';
    reminder.textContent = limitReached
        ? '* Limit reached! Reduce an item to add another.'
        : '* Maximum ' + MAX_ITEMS + ' items per booking.';

    FIELDS.forEach(id => {
        const el = document.getElementById(id);
        const val = parseInt(el.value) || 0;
        el.disabled = limitReached && val === 0;
        if (id === 'bucketQty' || id === 'otherQty') {
            el.style.backgroundColor = el.disabled ? '#e2e2e2' : '#ffffff';
        } else {
            el.style.backgroundColor = el.disabled ? '#b9b5c4' : '#E8E9DE';
        }
    });
}

function calculateTotal() {
    let price = 0;
    FIELDS.forEach(id => {
        price += (parseInt(document.getElementById(id).value) || 0) * PRICES[id];
    });
    if (document.getElementById('emergencyCheckbox').checked) price += EMERGENCY_FEE;
    document.getElementById('totalPrice').textContent = price.toFixed(2);
}

function submitBooking() {
    if (!selectedCollegeName) {
        alert("Please select a Residential College first.");
        return false;
    }

    const total = totalItems();
    if (total <= 0) {
        alert("Please select at least 1 item to book storage.");
        return false;
    }
    if (total > MAX_ITEMS) {
        alert("You can only book a maximum of " + MAX_ITEMS + " items per booking.");
        return false;
    }

    const space = collegeSpaces[selectedCollegeName] ?? 0;
    if (total > space) {
        alert("Insufficient storage capacity in " + selectedCollegeName + ". Only " + space + " units remaining.");
        return false;
    }

    const dropDate   = document.getElementById('dropOffDatePicker').value;
    const pickupDate = document.getElementById('pickupDatePicker').value;

    if (!dropDate || !pickupDate) {
        alert("Please select both drop-off and pickup dates.");
        return false;
    }
    if (pickupDate <= dropDate) {
        alert("Pickup date must occur after the drop-off date.");
        return false;
    }
    if (!isDateAllowed(dropDate)) {
        alert("Selected drop-off date is outside the allowed booking period.");
        return false;
    }
    if (!isDateAllowed(pickupDate)) {
        alert("Selected pick-up date is outside the allowed booking period.");
        return false;
    }

    document.getElementById('dropOffDate').value = dropDate;
    document.getElementById('pickupDate').value  = pickupDate;

    const em = document.getElementById('emergency');
    if (document.getElementById('emergencyCheckbox').checked) {
        em.name = "emergency";
        em.value = "Y";
    } else {
        em.removeAttribute('name');
    }

    return true;
}
</script>

<?php endif; ?>
</body>
</html>
<?php
if (isset($colStmt) && $colStmt instanceof mysqli_stmt) {
    mysqli_stmt_close($colStmt);
}
if (isset($conn) && $conn instanceof mysqli) {
    mysqli_close($conn);
}
?>