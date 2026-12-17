<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Booking.php';

function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function validDate(string $value): bool { $d = DateTime::createFromFormat('Y-m-d', $value); return $d && $d->format('Y-m-d') === $value; }

$error = '';
$success = '';
$halls = [];
$bookedSlots = [];
$selectedHall = (int)($_POST['hall_id'] ?? $_GET['hall_id'] ?? 0);
$selectedDate = (string)($_POST['booking_date'] ?? $_GET['date'] ?? date('Y-m-d'));
if (!validDate($selectedDate)) $selectedDate = date('Y-m-d');
$booking = null;

try {
    $database = new Database();
    $booking = new Booking($database->getConnection());
    $halls = $booking->getHalls();
    if ($selectedHall === 0 && $halls) $selectedHall = (int)$halls[0]['id'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Сессия формы устарела. Обновите страницу и повторите попытку.');
        }
        $hallId = filter_var($_POST['hall_id'] ?? null, FILTER_VALIDATE_INT);
        $date = (string)($_POST['booking_date'] ?? '');
        $time = (string)($_POST['start_time'] ?? '');
        $duration = filter_var($_POST['duration'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string)($_POST['client_name'] ?? ''));
        $phone = trim((string)($_POST['client_phone'] ?? ''));
        $payment = (string)($_POST['payment_method'] ?? '');
        $equipment = $_POST['equipment'] ?? [];
        if (!is_array($equipment)) $equipment = [];

        if (!$hallId || !in_array($hallId, array_map(fn($h) => (int)$h['id'], $halls), true)) throw new InvalidArgumentException('Выберите зал из списка.');
        if (!validDate($date)) throw new InvalidArgumentException('Укажите корректную дату.');
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) throw new InvalidArgumentException('Укажите корректное время начала.');
        if (!$duration || $duration < 1 || $duration > 12) throw new InvalidArgumentException('Продолжительность должна быть от 1 до 12 часов.');
        if ($name === '' || mb_strlen($name) > 100) throw new InvalidArgumentException('Укажите имя клиента (не более 100 символов).');
        if ($phone === '' || mb_strlen($phone) > 20 || !preg_match('/^[0-9+()\-\s]{5,20}$/', $phone)) throw new InvalidArgumentException('Укажите корректный телефон.');
        if (!in_array($payment, ['onsite', 'sbp'], true)) throw new InvalidArgumentException('Выберите способ оплаты.');
        if ($date < date('Y-m-d')) throw new InvalidArgumentException('Нельзя выбрать дату в прошлом.');
        $endDateTime = (new DateTimeImmutable($date . ' ' . $time))->modify('+' . $duration . ' hours');
        $endTime = $endDateTime->format('H:i:s');

        $price = $booking->calculateFinalPrice((int)$hallId, $date, $time, (int)$duration, $equipment);
        if (!$booking->isSlotAvailable((int)$hallId, $date, $time . ':00', $endTime)) {
            throw new RuntimeException('Выбранное время пересекается с другой заявкой. Выберите другой интервал.');
        }
        $booking->createBooking([
            'hall_id' => (int)$hallId, 'client_name' => $name, 'client_phone' => $phone,
            'booking_date' => $date, 'start_time' => $time . ':00', 'duration' => (int)$duration,
            'equipment' => $equipment, 'payment_method' => $payment, 'total_price' => $price['total'],
        ]);
        $success = 'Заявка отправлена и ожидает подтверждения.';
        $selectedHall = (int)$hallId;
        $selectedDate = $date;
    }

    if ($selectedHall > 0 && validDate($selectedDate)) {
        $bookedSlots = $booking->getBookedSlots($selectedHall, $selectedDate);
    }
} catch (Throwable $exception) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') $error = $exception instanceof PDOException ? 'Не удалось сохранить заявку. Проверьте подключение к базе данных.' : $exception->getMessage();
    elseif (!$booking) $error = 'Не удалось подключиться к базе данных. Проверьте настройки в classes/Database.php и импортируйте database.sql.';
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$hallName = '';
foreach ($halls as $hall) if ((int)$hall['id'] === $selectedHall) $hallName = $hall['name'];
$slots = [];
for ($hour = 8; $hour < 22; $hour++) $slots[] = sprintf('%02d:00', $hour);
$slotStates = [];
foreach ($slots as $slot) {
    $slotStart = new DateTimeImmutable($selectedDate . ' ' . $slot);
    $slotEnd = $slotStart->modify('+1 hour');
    $state = 'free';
    foreach ($bookedSlots as $row) {
        $existingStart = new DateTimeImmutable($row['booking_date'] . ' ' . $row['start_time']);
        $existingEnd = new DateTimeImmutable($row['booking_date'] . ' ' . $row['end_time']);
        if ($existingEnd <= $existingStart) $existingEnd = $existingEnd->modify('+1 day');
        if ($slotStart < $existingEnd && $slotEnd > $existingStart) {
            $state = $row['status'] === 'confirmed' ? 'busy' : 'pending';
            break;
        }
    }
    $slotStates[] = ['time' => $slot, 'state' => $state];
}

$chartData = [];
for ($hour = 8; $hour < 22; $hour++) {
    $slotStart = new DateTimeImmutable($selectedDate . ' ' . sprintf('%02d:00', $hour));
    $slotEnd = $slotStart->modify('+1 hour');
    $occupied = false;
    foreach ($bookedSlots as $row) {
        $existingStart = new DateTimeImmutable($row['booking_date'] . ' ' . $row['start_time']);
        $existingEnd = new DateTimeImmutable($row['booking_date'] . ' ' . $row['end_time']);
        if ($existingEnd <= $existingStart) $existingEnd = $existingEnd->modify('+1 day');
        if ($slotStart < $existingEnd && $slotEnd > $existingStart) { $occupied = true; break; }
    }
    $chartData[] = ['hour' => sprintf('%02d:00', $hour), 'percent' => $occupied ? 100 : 0];
}

if (isset($_GET['schedule_data']) && $_GET['schedule_data'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['slots' => $bookedSlots, 'chart' => $chartData], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ContentLab — бронирование залов</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/style.css" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js" defer></script>
  <script src="assets/script.js" defer></script>
</head>
<body>
<header class="site-header"><div class="container-fluid page-shell"><a class="brand" href="index.php">Content<span>Lab</span></a></div></header>
<main class="container-fluid page-shell py-3 py-lg-4">
  <?php if ($success): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
  <div class="row g-4 align-items-start">
    <section class="col-12 col-xl-7" aria-labelledby="schedule-title">
      <div class="panel schedule-panel">
        <div class="section-heading"><span class="heading-mark" aria-hidden="true">▦</span><h1 id="schedule-title">Расписание залов</h1></div>
        <div class="schedule-filters">
          <label class="visually-hidden" for="scheduleHall">Зал расписания</label>
          <select class="form-select dark-control" id="scheduleHall" name="schedule_hall">
            <?php foreach ($halls as $hall): ?><option value="<?= (int)$hall['id'] ?>" <?= (int)$hall['id'] === $selectedHall ? 'selected' : '' ?>><?= e($hall['name']) ?></option><?php endforeach; ?>
          </select>
          <label class="visually-hidden" for="scheduleDate">Дата расписания</label>
          <input class="form-control dark-control" type="date" id="scheduleDate" value="<?= e($selectedDate) ?>">
        </div>
        <div class="schedule-table-wrap">
          <div class="schedule-grid" id="scheduleBody" aria-live="polite">
            <?php foreach ($slotStates as $slot): ?>
              <div class="time-slot status-<?= e($slot['state']) ?>" data-state="<?= e($slot['state']) ?>">
                <strong><?= e($slot['time']) ?></strong>
                <span><?= $slot['state'] === 'free' ? 'Свободно' : ($slot['state'] === 'pending' ? 'Ожидает' : 'Занято') ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="schedule-legend" aria-label="Обозначения расписания">
          <span><i class="legend-dot dot-free"></i>Свободно</span>
          <span><i class="legend-dot dot-pending"></i>Ожидает подтверждения</span>
          <span><i class="legend-dot dot-busy"></i>Занято</span>
        </div>
        <div class="chart-section"><div class="chart-title"><span class="heading-mark" aria-hidden="true">▥</span><h2>Загруженность выбранного зала</h2></div><div class="chart-wrap"><canvas id="scheduleChart" aria-label="График загруженности выбранного зала по часам"></canvas></div></div>
      </div>
    </section>

    <section class="col-12 col-xl-5" aria-labelledby="booking-title">
      <div class="panel booking-panel">
        <div class="section-heading"><span class="heading-mark" aria-hidden="true">✎</span><h2 id="booking-title">Бронирование</h2></div>
        <form method="post" id="bookingForm" novalidate>
          <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
          <div class="mb-3"><label class="form-label" for="hallSelect">Выбор зала</label>
            <select class="form-select dark-control" id="hallSelect" name="hall_id" required>
              <option value="">Выберите зал</option><?php foreach ($halls as $hall): ?><option value="<?= (int)$hall['id'] ?>" data-price="<?= e((string)$hall['base_price']) ?>" <?= (int)$hall['id'] === $selectedHall ? 'selected' : '' ?>><?= e($hall['name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="row g-3 mb-3"><div class="col-7"><label class="form-label" for="bookingDate">Дата съёмки</label><input class="form-control dark-control" type="date" id="bookingDate" name="booking_date" min="<?= date('Y-m-d') ?>" value="<?= e($selectedDate) ?>" required></div>
            <div class="col-5"><label class="form-label" for="startTime">Время начала</label><input class="form-control dark-control" type="time" id="startTime" name="start_time" value="09:00" required></div></div>
          <div class="mb-4"><label class="form-label" for="duration">Продолжительность (часы)</label><select class="form-select dark-control duration-control" id="duration" name="duration" required><?php for ($i=1;$i<=12;$i++): ?><option value="<?= $i ?>" <?= $i===1?'selected':'' ?>><?= $i ?> <?= $i===1?'час':($i<5?'часа':'часов') ?></option><?php endfor; ?></select></div>
          <fieldset class="mb-4"><legend class="form-label">Дополнительное оборудование</legend><div class="equipment-grid">
            <label class="check-option"><input type="checkbox" name="equipment[]" value="light" data-cost="500"><span>Импульсный свет (+500 ₽)</span></label>
            <label class="check-option"><input type="checkbox" name="equipment[]" value="smoke" data-cost="800"><span>Дым-машина (+800 ₽)</span></label>
            <label class="check-option"><input type="checkbox" name="equipment[]" value="projector" data-cost="700"><span>Проектор (+700 ₽)</span></label>
          </div></fieldset>

          </div></fieldset>
          <div class="mb-4"><label class="form-label" for="clientName">Информация о клиенте</label><div class="row g-3"><div class="col-6"><input class="form-control dark-control" type="text" id="clientName" name="client_name" maxlength="100" placeholder="Ваше имя" required></div><div class="col-6"><input class="form-control dark-control" type="tel" id="clientPhone" name="client_phone" maxlength="20" placeholder="Телефон" required></div></div></div>
          <fieldset class="mb-4"><legend class="form-label">Способ оплаты</legend><div class="payment-options"><label class="radio-option"><input type="radio" name="payment_method" value="onsite" checked><span>При очном посещении</span></label><label class="radio-option"><input type="radio" name="payment_method" value="sbp"><span>Перевод по СБП</span></label></div></fieldset>
          <div class="price-box"><div><span class="price-label">Итоговая стоимость</span><strong id="totalPrice">—</strong></div><button class="details-toggle" type="button" id="detailsToggle" aria-expanded="false">Детали расчёта <span>⌄</span></button><div class="price-details" id="priceDetails" hidden><div><span>Аренда</span><b id="rentalPrice">—</b></div><div><span>Ночная надбавка</span><b id="nightPrice">—</b></div><div><span>Оборудование</span><b id="equipmentPrice">—</b></div><div><span>Скидка</span><b id="discountPrice">—</b></div><p id="priceNote" class="price-note"></p></div></div>
          <div class="availability-message" id="availabilityMessage" role="status" aria-live="polite"></div>
          <button class="btn submit-btn w-100" type="submit" id="submitBooking">Отправить</button>
        </form>
      </div>
    </section>
  </div>
</main>
<script>
window.CONTENTLAB = {
  halls: <?= json_encode(array_map(fn($h) => ['id'=>(int)$h['id'], 'name'=>$h['name'], 'price'=>(float)$h['base_price']], $halls), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
  slots: <?= json_encode($bookedSlots, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
  selectedHall: <?= (int)$selectedHall ?>,
  selectedDate: <?= json_encode($selectedDate) ?>,
  chart: <?= json_encode($chartData, JSON_UNESCAPED_UNICODE) ?>,
  scheduleUrl: 'index.php'
};
</script>
</body></html>