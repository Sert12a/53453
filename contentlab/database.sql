CREATE DATABASE IF NOT EXISTS contentlab_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE contentlab_db;

CREATE TABLE IF NOT EXISTS halls (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  base_price DECIMAL(10,2) NOT NULL DEFAULT 0.00
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bookings (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  hall_id INT NOT NULL,
  client_name VARCHAR(100) NOT NULL,
  client_phone VARCHAR(20) NOT NULL,
  booking_date DATE NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  duration INT NOT NULL,
  equipment TEXT NULL,
  payment_method VARCHAR(50) NOT NULL,
  total_price DECIMAL(10,2) NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'pending',
  CONSTRAINT fk_bookings_halls FOREIGN KEY (hall_id) REFERENCES halls(id),
  INDEX idx_booking_lookup (hall_id, booking_date, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Цены залов в исходном задании не указаны. Замените 0.00 на утверждённые тарифы.
INSERT INTO halls (id, name, base_price) VALUES
(1, 'Зал с циклорамой', 0.00),
(2, 'Неоновая комната', 0.00),
(3, 'Интерьерный зал', 0.00)
ON DUPLICATE KEY UPDATE name = VALUES(name);
