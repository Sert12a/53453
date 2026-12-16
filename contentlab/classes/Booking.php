<?php
declare(strict_types=1);

final class Booking
{
    public function __construct(private PDO $db) {}

    public function getHalls(): array
    {
        return $this->db->query('SELECT id, name, base_price FROM halls ORDER BY id')->fetchAll();
    }

    public function getBookedSlots(int $hallId, string $date): array
    {
        $from = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $to = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $stmt = $this->db->prepare("SELECT id, booking_date, start_time, end_time, duration, status
            FROM bookings WHERE hall_id = ? AND booking_date BETWEEN ? AND ?
            AND status IN ('pending', 'confirmed') ORDER BY booking_date, start_time");
        $stmt->execute([$hallId, $from, $to]);
        return $stmt->fetchAll();
    }

    private function intervalDateTimes(string $date, string $start, string $end): array
    {
        $startAt = new DateTimeImmutable($date . ' ' . $start);
        $endAt = new DateTimeImmutable($date . ' ' . $end);
        if ($endAt <= $startAt) {
            $endAt = $endAt->modify('+1 day');
        }
        return [$startAt, $endAt];
    }

    public function isSlotAvailable(int $hallId, string $date, string $startTime, string $endTime): bool
    {
        [$newStart, $newEnd] = $this->intervalDateTimes($date, $startTime, $endTime);
        $rows = $this->getBookedSlots($hallId, $date);

        foreach ($rows as $row) {
            [$existingStart, $existingEnd] = $this->intervalDateTimes(
                $row['booking_date'], $row['start_time'], $row['end_time']
            );
            if ($newStart < $existingEnd && $newEnd > $existingStart) {
                return false;
            }
        }
        return true;
    }

    public function calculateFinalPrice(int $hallId, string $date, string $startTime, int $duration, array $equipment): array
    {
        $stmt = $this->db->prepare('SELECT base_price FROM halls WHERE id = ?');
        $stmt->execute([$hallId]);
        $hall = $stmt->fetch();
        if (!$hall) {
            throw new InvalidArgumentException('Выбранный зал не найден.');
        }

        $baseRate = (float)$hall['base_price'];
        $day = new DateTimeImmutable($date);
        $weekend = (int)$day->format('N') >= 6;
        $hourlyRate = $baseRate * ($weekend ? 1.2 : 1.0);
        $rental = $hourlyRate * $duration;

        $nightHours = 0;
        $start = new DateTimeImmutable($date . ' ' . $startTime);
        for ($i = 0; $i < $duration; $i++) {
            $hour = (int)$start->modify("+{$i} hours")->format('G');
            if ($hour >= 21 || $hour < 8) {
                $nightHours++;
            }
        }
        $nightFee = $nightHours * 300;

        $equipmentPrices = [
            'light' => 500,     // Импульсный свет
            'smoke' => 800,     // Дым-машина
            'projector' => 700, // Проекто

        ];
        $equipmentTotal = 0;
        foreach (array_unique($equipment) as $item) {
            if (!array_key_exists($item, $equipmentPrices)) {
                throw new InvalidArgumentException('Выбрано неизвестное оборудование.');
            }
            $equipmentTotal += $equipmentPrices[$item];
        }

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

    public function createBooking(array $data): int
    {
        $this->db->beginTransaction();
        try {
            // Блокируем строку зала: параллельные заявки на один зал проходят проверку по очереди.
            $lock = $this->db->prepare('SELECT id FROM halls WHERE id = ? FOR UPDATE');
            $lock->execute([(int)$data['hall_id']]);
            if (!$lock->fetch()) {
                throw new InvalidArgumentException('Выбранный зал не найден.');
            }
            $end = (new DateTimeImmutable($data['booking_date'] . ' ' . $data['start_time']))
                ->modify('+' . (int)$data['duration'] . ' hours')->format('H:i:s');
            if (!$this->isSlotAvailable((int)$data['hall_id'], $data['booking_date'], $data['start_time'], $end)) {
                throw new RuntimeException('Это время уже занято другой заявкой. Обновите расписание и выберите другой интервал.');
            }
            $stmt = $this->db->prepare("INSERT INTO bookings
                (hall_id, client_name, client_phone, booking_date, start_time, end_time, duration, equipment, payment_method, total_price, status)
                VALUES (:hall_id, :client_name, :client_phone, :booking_date, :start_time, :end_time, :duration, :equipment, :payment_method, :total_price, 'pending')");
            $stmt->execute([
                ':hall_id' => $data['hall_id'],
                ':client_name' => $data['client_name'],
                ':client_phone' => $data['client_phone'],
                ':booking_date' => $data['booking_date'],
                ':start_time' => $data['start_time'],
                ':duration' => $data['duration'],
                ':end_time' => $end,
                ':equipment' => implode(',', $data['equipment']),
                ':payment_method' => $data['payment_method'],
                ':total_price' => $data['total_price'],
            ]);
            $id = (int)$this->db->lastInsertId();
            $this->db->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }
}