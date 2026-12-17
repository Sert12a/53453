<?php
declare(strict_types=1);

// В этом классе находятся основные действия с бронированиями.
final class Booking
{
    public function __construct(private PDO $db) {}

    // Получаем список залов и их почасовую стоимость.
    public function getHalls(): array
    {
        return $this->db->query(
            'SELECT id, name, base_price FROM halls ORDER BY id'
        )->fetchAll();
    }

    // Получаем заявки выбранного зала за выбранную дату и соседние дни.
    // Соседние дни нужны, если бронирование переходит через полночь.
    public function getBookedSlots(int $hallId, string $date): array
    {
        $from = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $to = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');

        $stmt = $this->db->prepare(
            "SELECT id, booking_date, start_time, end_time, duration, status
             FROM bookings
             WHERE hall_id = ?
               AND booking_date BETWEEN ? AND ?
               AND status IN ('pending', 'confirmed')
             ORDER BY booking_date, start_time"
        );
        $stmt->execute([$hallId, $from, $to]);

        return $stmt->fetchAll();
    }

    // Превращаем дату и время начала/окончания в полноценные даты.
    // Если время окончания меньше времени начала, значит бронь закончится на следующий день.
    private function intervalDateTimes(string $date, string $start, string $end): array
    {
        $startAt = new DateTimeImmutable($date . ' ' . $start);
        $endAt = new DateTimeImmutable($date . ' ' . $end);

        if ($endAt <= $startAt) {
            $endAt = $endAt->modify('+1 day');
        }

        return [$startAt, $endAt];
    }

    // Проверяем, свободно ли выбранное время.
    public function isSlotAvailable(
        int $hallId,
        string $date,
        string $startTime,
        string $endTime
    ): bool {
        [$newStart, $newEnd] = $this->intervalDateTimes($date, $startTime, $endTime);
        $rows = $this->getBookedSlots($hallId, $date);

        foreach ($rows as $row) {
            [$existingStart, $existingEnd] = $this->intervalDateTimes(
                $row['booking_date'],
                $row['start_time'],
                $row['end_time']
            );

            // Если интервалы пересекаются, время уже занято.
            if ($newStart < $existingEnd && $newEnd > $existingStart) {
                return false;
            }
        }

        return true;
    }

    // Считаем стоимость на сервере, чтобы итог нельзя было подменить в браузере.
    public function calculateFinalPrice(
        int $hallId,
        string $date,
        string $startTime,
        int $duration,
        array $equipment
    ): array {
        $stmt = $this->db->prepare('SELECT base_price FROM halls WHERE id = ?');
        $stmt->execute([$hallId]);
        $hall = $stmt->fetch();

        if (!$hall) {
            throw new InvalidArgumentException('Выбранный зал не найден.');
        }

        $baseRate = (float)$hall['base_price'];
        $day = new DateTimeImmutable($date);
        $weekend = (int)$day->format('N') >= 6;

        // В выходные стоимость часа увеличивается на 20 процентов.
        $hourlyRate = $baseRate * ($weekend ? 1.2 : 1.0);
        $rental = $hourlyRate * $duration;

        // Считаем, сколько часов попадает в ночной период 21:00–08:00.
        $nightHours = 0;
        $start = new DateTimeImmutable($date . ' ' . $startTime);

        for ($i = 0; $i < $duration; $i++) {
            $hour = (int)$start->modify("+{$i} hours")->format('G');

            if ($hour >= 21 || $hour < 8) {
                $nightHours++;
            }
        }

        $nightFee = $nightHours * 300;

        // Стоимость оборудования оставлена такой же, как в исходном проекте.
        $equipmentPrices = [
            'light' => 500,     // Импульсный свет
            'smoke' => 800,     // Дым-машина
            'projector' => 700, // Проектор
        ];

        $equipmentTotal = 0;
        foreach (array_unique($equipment) as $item) {
            if (!array_key_exists($item, $equipmentPrices)) {
                throw new InvalidArgumentException('Выбрано неизвестное оборудование.');
            }

            $equipmentTotal += $equipmentPrices[$item];
        }

        // Скидка 10 процентов действует при аренде от четырёх часов.
        $discount = $duration >= 4 ? round($rental * 0.10, 2) : 0.0;
        $total = max(0, $rental - $discount) + $nightFee + $equipmentTotal;

        return [
            'base_rate' => $baseRate,
            'weekend' => $weekend,
            'rental' => round($rental, 2),
            'night_hours' => $nightHours,
            'night_fee' => round($nightFee, 2),
            'equipment_total' => round($equipmentTotal, 2),
            'discount' => round($discount, 2),
            'total' => round($total, 2),
        ];
    }

    // Сохраняем новую заявку.
    public function createBooking(array $data): int
    {
        $this->db->beginTransaction();

        try {
            // Блокируем выбранный зал на время проверки и сохранения заявки.
            $lock = $this->db->prepare('SELECT id FROM halls WHERE id = ? FOR UPDATE');
            $lock->execute([(int)$data['hall_id']]);

            if (!$lock->fetch()) {
                throw new InvalidArgumentException('Выбранный зал не найден.');
            }

            $end = (new DateTimeImmutable(
                $data['booking_date'] . ' ' . $data['start_time']
            ))->modify('+' . (int)$data['duration'] . ' hours')->format('H:i:s');

            // Повторная проверка нужна, чтобы две заявки не заняли одно время одновременно.
            if (!$this->isSlotAvailable(
                (int)$data['hall_id'],
                $data['booking_date'],
                $data['start_time'],
                $end
            )) {
                throw new RuntimeException(
                    'Это время уже занято другой заявкой. Обновите расписание и выберите другой интервал.'
                );
            }

            $stmt = $this->db->prepare(
                "INSERT INTO bookings
                (hall_id, client_name, client_phone, booking_date, start_time, end_time,
                 duration, equipment, payment_method, total_price, status)
                VALUES
                (:hall_id, :client_name, :client_phone, :booking_date, :start_time, :end_time,
                 :duration, :equipment, :payment_method, :total_price, 'pending')"
            );

            $stmt->execute([
                ':hall_id' => $data['hall_id'],
                ':client_name' => $data['client_name'],
                ':client_phone' => $data['client_phone'],
                ':booking_date' => $data['booking_date'],
                ':start_time' => $data['start_time'],
                ':end_time' => $end,
                ':duration' => $data['duration'],
                ':equipment' => implode(',', $data['equipment']),
                ':payment_method' => $data['payment_method'],
                ':total_price' => $data['total_price'],
            ]);

            $id = (int)$this->db->lastInsertId();
            $this->db->commit();

            return $id;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $exception;
        }
    }
}
