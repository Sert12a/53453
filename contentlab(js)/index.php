<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Booking.php';

// Экранируем текст перед выводом на страницу.
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Проверяем, что дата существует и записана в формате ГГГГ-ММ-ДД.
function validDate(string $value): bool
{
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

// Переводим сумму в привычный формат с рублями.
function money(float $value): string
{
    return number_format($value, 0, ',', ' ') . ' ₽';
}

$error = '';
$success = '';
$halls = [];
$bookedSlots = [];
$price = null;

// Значения для расписания берём из отдельной GET-формы.
$selectedHall = (int)($_GET['schedule_hall'] ?? 0);
$selectedDate = (string)($_GET['schedule_date'] ?? date('Y-m-d'));

if (!validDate($selectedDate)) {
    $selectedDate = date('Y-m-d');
}

// Значения формы бронирования. После отправки они остаются на странице.
$formHallId = (int)($_POST['hall_id'] ?? $selectedHall);
$formDate = (string)($_POST['booking_date'] ?? $selectedDate);
$formTime = (string)($_POST['start_time'] ?? '09:00');
$formDuration = (int)($_POST['duration'] ?? 1);
$formName = trim((string)($_POST['client_name'] ?? ''));
$formPhone = trim((string)($_POST['client_phone'] ?? ''));
$formPayment = (string)($_POST['payment_method'] ?? 'onsite');
$formEquipment = $_POST['equipment'] ?? [];

if (!is_array($formEquipment)) {
    $formEquipment = [];
}

// Создаём токен, чтобы форма не отправлялась с чужой страницы.
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$booking = null;

try {
    // Подключаем базу и получаем список залов.
    $database = new Database();
    $booking = new Booking($database->getConnection());
    $halls = $booking->getHalls();

    if (!$halls) {
        throw new RuntimeException('В базе данных пока нет залов. Проверьте таблицу halls.');
    }

    $hallIds = array_map(static fn($hall) => (int)$hall['id'], $halls);

    // Если зал не был выбран, показываем первый зал из базы.
    if ($selectedHall === 0 || !in_array($selectedHall, $hallIds, true)) {
        $selectedHall = $hallIds[0];
    }

    if ($formHallId === 0 || !in_array($formHallId, $hallIds, true)) {
        $formHallId = $selectedHall;
    }

    // Обрабатываем две операции одной формы: расчёт и отправку заявки.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Срок действия формы истёк. Обновите страницу и повторите попытку.');
        }

        $action = (string)($_POST['action'] ?? '');

        if (!in_array($action, ['calculate', 'book'], true)) {
            throw new RuntimeException('Не удалось определить действие формы.');
        }

        // Проверяем общие поля, которые нужны и для расчёта, и для бронирования.
        $hallId = filter_var($_POST['hall_id'] ?? null, FILTER_VALIDATE_INT);
        $date = (string)($_POST['booking_date'] ?? '');
        $time = (string)($_POST['start_time'] ?? '');
        $duration = filter_var($_POST['duration'] ?? null, FILTER_VALIDATE_INT);

        if (!$hallId || !in_array($hallId, $hallIds, true)) {
            throw new InvalidArgumentException('Выберите зал из списка.');
        }

        if (!validDate($date)) {
            throw new InvalidArgumentException('Укажите корректную дату.');
        }

        if ($date < date('Y-m-d')) {
            throw new InvalidArgumentException('Нельзя выбрать дату в прошлом.');
        }

        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new InvalidArgumentException('Укажите корректное время начала.');
        }

        if (!$duration || $duration < 1 || $duration > 12) {
            throw new InvalidArgumentException('Продолжительность должна быть от 1 до 12 часов.');
        }

        // Список оборудования проверяем на сервере.
        $allowedEquipment = ['light', 'smoke', 'projector'];
        foreach ($formEquipment as $item) {
            if (!is_string($item) || !in_array($item, $allowedEquipment, true)) {
                throw new InvalidArgumentException('Выбрано неизвестное оборудование.');
            }
        }

        $formHallId = (int)$hallId;
        $formDate = $date;
        $formTime = $time;
        $formDuration = (int)$duration;

        // Считаем стоимость заново на сервере.
        $price = $booking->calculateFinalPrice(
            $formHallId,
            $formDate,
            $formTime,
            $formDuration,
            $formEquipment
        );

        $endDateTime = (new DateTimeImmutable($formDate . ' ' . $formTime))
            ->modify('+' . $formDuration . ' hours');
        $endTime = $endDateTime->format('H:i:s');

        // Перед расчётом и сохранением проверяем свободное время.
        if (!$booking->isSlotAvailable(
            $formHallId,
            $formDate,
            $formTime . ':00',
            $endTime
        )) {
            throw new RuntimeException(
                'Выбранное время пересекается с другой заявкой. Обновите расписание и выберите другой интервал.'
            );
        }

        if ($action === 'book') {
            // Для окончательной отправки дополнительно нужны имя, телефон и способ оплаты.
            if ($formName === '' || mb_strlen($formName) > 100) {
                throw new InvalidArgumentException('Укажите имя клиента (не более 100 символов).');
            }

            if (
                $formPhone === '' ||
                mb_strlen($formPhone) > 20 ||
                !preg_match('/^[0-9+()\-\s]{5,20}$/', $formPhone)
            ) {
                throw new InvalidArgumentException('Укажите корректный телефон.');
            }

            if (!in_array($formPayment, ['onsite', 'sbp'], true)) {
                throw new InvalidArgumentException('Выберите способ оплаты.');
            }

            // Сохраняем заявку. В базе ей автоматически присваивается статус pending.
            $booking->createBooking([
                'hall_id' => $formHallId,
                'client_name' => $formName,
                'client_phone' => $formPhone,
                'booking_date' => $formDate,
                'start_time' => $formTime . ':00',
                'duration' => $formDuration,
                'equipment' => $formEquipment,
                'payment_method' => $formPayment,
                'total_price' => $price['total'],
            ]);

            $success = 'Заявка отправлена и ожидает подтверждения.';
        } else {
            // Если нажата кнопка расчёта, заявку не сохраняем.
            $success = 'Стоимость рассчитана. Проверьте данные и нажмите «Отправить» для создания заявки.';
        }

        // После работы с формой показываем расписание того же зала и даты.
        $selectedHall = $formHallId;
        $selectedDate = $formDate;
    }

    // Загружаем занятость только выбранного зала.
    $bookedSlots = $booking->getBookedSlots($selectedHall, $selectedDate);
} catch (Throwable $exception) {
    // Показываем понятную ошибку, а технические подробности не выводим посетителям сайта.
    $error = $exception instanceof PDOException
        ? 'Не удалось подключиться к базе данных. Проверьте адрес, порт, имя базы и настройки MySQL в classes/Database.php.'
        : $exception->getMessage();
}

// Формируем список часов. Каждый квадрат показывает час начала интервала.
$slots = [];
for ($hour = 8; $hour < 22; $hour++) {
    $slots[] = sprintf('%02d:00', $hour);
}

$slotStates = [];
$chartData = [];

foreach ($slots as $slot) {
    $slotStart = new DateTimeImmutable($selectedDate . ' ' . $slot);
    $slotEnd = $slotStart->modify('+1 hour');
    $state = 'free';

    foreach ($bookedSlots as $row) {
        $existingStart = new DateTimeImmutable($row['booking_date'] . ' ' . $row['start_time']);
        $existingEnd = new DateTimeImmutable($row['booking_date'] . ' ' . $row['end_time']);

        // Если бронь закончилась после полуночи, прибавляем один день.
        if ($existingEnd <= $existingStart) {
            $existingEnd = $existingEnd->modify('+1 day');
        }

        if ($slotStart < $existingEnd && $slotEnd > $existingStart) {
            $state = $row['status'] === 'confirmed' ? 'busy' : 'pending';
            break;
        }
    }

    $slotStates[] = [
        'time' => $slot,
        'state' => $state,
        'label' => $state === 'free'
            ? 'Свободно'
            : ($state === 'pending' ? 'Ожидает' : 'Занято'),
    ];

    // Для CSS-графика свободный час равен 0%, занятый — 100%.
    $chartData[] = [
        'hour' => $slot,
        'percent' => $state === 'free' ? 0 : 100,
    ];
}

// Находим название выбранного зала для заголовка.
$hallName = '';
foreach ($halls as $hall) {
    if ((int)$hall['id'] === $selectedHall) {
        $hallName = $hall['name'];
        break;
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ContentLab — бронирование залов</title>

    <!-- Bootstrap используется только для сетки и стандартных элементов формы. -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/style.css" rel="stylesheet">
</head>
<body>
<header class="site-header">
    <div class="container-fluid page-shell">
        <a class="brand" href="index.php">Content<span>Lab</span></a>
    </div>
</header>

<main class="container-fluid page-shell py-3 py-lg-4">
    <?php if ($success): ?>
        <div class="alert alert-success" role="status"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="row g-4 align-items-start">
        <!-- Левая колонка: расписание выбранного зала. -->
        <section class="col-12 col-xl-7" aria-labelledby="schedule-title">
            <div class="panel schedule-panel">
                <div class="section-heading">
                    <span class="heading-mark" aria-hidden="true">▦</span>
                    <h1 id="schedule-title">Расписание залов</h1>
                </div>

                <!-- Форма обновляет расписание средствами PHP, без JavaScript. -->
                <form method="get" action="index.php" class="schedule-filters">
                    <label class="visually-hidden" for="scheduleHall">Зал расписания</label>
                    <select class="form-select dark-control" id="scheduleHall" name="schedule_hall">
                        <?php foreach ($halls as $hall): ?>
                            <option value="<?= (int)$hall['id'] ?>"
                                <?= (int)$hall['id'] === $selectedHall ? 'selected' : '' ?>>
                                <?= e($hall['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <label class="visually-hidden" for="scheduleDate">Дата расписания</label>
                    <input
                        class="form-control dark-control"
                        type="date"
                        id="scheduleDate"
                        name="schedule_date"
                        value="<?= e($selectedDate) ?>"
                    >

                    <button class="btn update-btn" type="submit">Показать расписание</button>
                </form>

                <div class="selected-hall-name"><?= e($hallName) ?></div>

                <div class="schedule-table-wrap">
                    <div class="schedule-grid" aria-label="Временные интервалы выбранного зала">
                        <?php foreach ($slotStates as $slot): ?>
                            <div class="time-slot status-<?= e($slot['state']) ?>">
                                <strong><?= e($slot['time']) ?></strong>
                                <span><?= e($slot['label']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="schedule-legend" aria-label="Обозначения расписания">
                    <span><i class="legend-dot dot-free"></i>Свободно</span>
                    <span><i class="legend-dot dot-pending"></i>Ожидает подтверждения</span>
                    <span><i class="legend-dot dot-busy"></i>Занято</span>
                </div>

                <!-- График строится обычными HTML-элементами и CSS. -->
                <div class="chart-section">
                    <div class="chart-title">
                        <span class="heading-mark" aria-hidden="true">▥</span>
                        <h2>Загруженность выбранного зала</h2>
                    </div>

                    <div class="css-chart" aria-label="Загруженность зала по часам">
                        <?php foreach ($chartData as $bar): ?>
                            <div class="chart-column">
                                <div class="chart-bar-area">
                                    <div
                                        class="chart-bar <?= $bar['percent'] > 0 ? 'chart-bar-filled' : '' ?>"
                                        style="height: <?= (int)$bar['percent'] ?>%;"
                                        title="<?= e($bar['hour']) ?> — <?= (int)$bar['percent'] ?>%"
                                    ></div>
                                </div>
                                <span class="chart-hour"><?= e($bar['hour']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="chart-scale"><span>100%</span><span>50%</span><span>0%</span></div>
                </div>
            </div>
        </section>

        <!-- Правая колонка: форма бронирования. -->
        <section class="col-12 col-xl-5" aria-labelledby="booking-title">
            <div class="panel booking-panel">
                <div class="section-heading">
                    <span class="heading-mark" aria-hidden="true">✎</span>
                    <h2 id="booking-title">Бронирование</h2>
                </div>

                <form method="post" action="index.php" id="bookingForm">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">

                    <div class="mb-3">
                        <label class="form-label" for="hallSelect">Выбор зала</label>
                        <select class="form-select dark-control" id="hallSelect" name="hall_id" required>
                            <option value="">Выберите зал</option>
                            <?php foreach ($halls as $hall): ?>
                                <option value="<?= (int)$hall['id'] ?>"
                                    <?= (int)$hall['id'] === $formHallId ? 'selected' : '' ?>>
                                    <?= e($hall['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-7">
                            <label class="form-label" for="bookingDate">Дата съёмки</label>
                            <input
                                class="form-control dark-control"
                                type="date"
                                id="bookingDate"
                                name="booking_date"
                                min="<?= date('Y-m-d') ?>"
                                value="<?= e($formDate) ?>"
                                required
                            >
                        </div>
                        <div class="col-5">
                            <label class="form-label" for="startTime">Время начала</label>
                            <input
                                class="form-control dark-control"
                                type="time"
                                id="startTime"
                                name="start_time"
                                value="<?= e($formTime) ?>"
                                required
                            >
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label" for="duration">Продолжительность (часы)</label>
                        <select class="form-select dark-control duration-control" id="duration" name="duration" required>
                            <?php for ($i = 1; $i <= 12; $i++): ?>
                                <option value="<?= $i ?>" <?= $i === $formDuration ? 'selected' : '' ?>>
                                    <?= $i ?> <?= $i === 1 ? 'час' : ($i < 5 ? 'часа' : 'часов') ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <fieldset class="mb-4">
                        <legend class="form-label">Дополнительное оборудование</legend>
                        <div class="equipment-grid">
                            <label class="check-option">
                                <input type="checkbox" name="equipment[]" value="light"
                                    <?= in_array('light', $formEquipment, true) ? 'checked' : '' ?>>
                                <span>Импульсный свет (+500 ₽)</span>
                            </label>
                            <label class="check-option">
                                <input type="checkbox" name="equipment[]" value="smoke"
                                    <?= in_array('smoke', $formEquipment, true) ? 'checked' : '' ?>>
                                <span>Дым-машина (+800 ₽)</span>
                            </label>
                            <label class="check-option">
                                <input type="checkbox" name="equipment[]" value="projector"
                                    <?= in_array('projector', $formEquipment, true) ? 'checked' : '' ?>>
                                <span>Проектор (+700 ₽)</span>
                            </label>
                        </div>
                    </fieldset>

                    <div class="mb-4">
                        <label class="form-label" for="clientName">Информация о клиенте</label>
                        <div class="row g-3">
                            <div class="col-6">
                                <input
                                    class="form-control dark-control"
                                    type="text"
                                    id="clientName"
                                    name="client_name"
                                    maxlength="100"
                                    placeholder="Ваше имя"
                                    value="<?= e($formName) ?>"
                                >
                            </div>
                            <div class="col-6">
                                <input
                                    class="form-control dark-control"
                                    type="tel"
                                    id="clientPhone"
                                    name="client_phone"
                                    maxlength="20"
                                    placeholder="Телефон"
                                    value="<?= e($formPhone) ?>"
                                >
                            </div>
                        </div>
                    </div>

                    <fieldset class="mb-4">
                        <legend class="form-label">Способ оплаты</legend>
                        <div class="payment-options">
                            <label class="radio-option">
                                <input type="radio" name="payment_method" value="onsite"
                                    <?= $formPayment === 'onsite' ? 'checked' : '' ?>>
                                <span>При очном посещении</span>
                            </label>
                            <label class="radio-option">
                                <input type="radio" name="payment_method" value="sbp"
                                    <?= $formPayment === 'sbp' ? 'checked' : '' ?>>
                                <span>Перевод по СБП</span>
                            </label>
                        </div>
                    </fieldset>

                    <!-- После нажатия кнопки расчёта PHP пересчитывает цену и возвращает её на страницу. -->
                    <div class="price-box">
                        <div>
                            <span class="price-label">Итоговая стоимость</span>
                            <strong><?= $price ? e(money($price['total'])) : '—' ?></strong>
                        </div>
                    </div>

                    <div class="price-details">
                        <div><span>Аренда</span><b><?= $price ? e(money($price['rental'])) : '—' ?></b></div>
                        <div><span>Ночная надбавка (<?= $price ? (int)$price['night_hours'] : '—' ?> ч.)</span><b><?= $price ? e(money($price['night_fee'])) : '—' ?></b></div>
                        <div><span>Оборудование</span><b><?= $price ? e(money($price['equipment_total'])) : '—' ?></b></div>
                        <div><span>Скидка</span><b><?= $price ? '−' . e(money($price['discount'])) : '—' ?></b></div>
                        <?php if ($price && $price['weekend']): ?>
                            <p class="price-note">Применён тариф выходного дня (+20%).</p>
                        <?php elseif ($price): ?>
                            <p class="price-note">Применён обычный тариф.</p>
                        <?php endif; ?>
                    </div>

                    <div class="form-actions">
                        <button class="btn calculate-btn w-100" type="submit" name="action" value="calculate">
                            Рассчитать стоимость
                        </button>
                        <button class="btn submit-btn w-100" type="submit" name="action" value="book">
                            Отправить
                        </button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</main>
</body>
</html>
