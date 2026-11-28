-- Craveh — Group 6 — Integrative Programming (IT 3206N)
-- Migration 002: delivery tracking timestamps and the status audit trail.
--
-- Run ONCE against craveh_group6, AFTER 001_integrations.sql:
--   phpMyAdmin > select craveh_group6 > Import > this file > Go
--
-- Additive. No table is dropped and no existing row is lost.

USE `craveh_group6`;

START TRANSACTION;

-- ─────────────────────────────────────────────────────────────────────────
-- 1. orders — when each delivery milestone happened
-- ─────────────────────────────────────────────────────────────────────────
-- dispatched_at is what makes live tracking possible without a GPS device.
-- The courier's position is derived from how long ago the order left the
-- kitchen, interpolated along the route. Swap in real telemetry later and
-- the API contract does not change.
ALTER TABLE `orders`
  ADD COLUMN `dispatched_at` timestamp NULL DEFAULT NULL AFTER `status`,
  ADD COLUMN `delivered_at` timestamp NULL DEFAULT NULL AFTER `dispatched_at`;

-- ─────────────────────────────────────────────────────────────────────────
-- 2. order_status_history — who changed what, and when
-- ─────────────────────────────────────────────────────────────────────────
-- The orders table holds the CURRENT status; this holds how it got there.
-- Two different systems move an order: a human in the admin panel, and the
-- payment webhook confirming a GCash payment. `source` records which, so an
-- unexpected status can be traced to the system that caused it.
--
-- changed_by is ON DELETE SET NULL, not CASCADE: deleting a staff account
-- must not erase the record that they dispatched an order.
CREATE TABLE IF NOT EXISTS `order_status_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `from_status` varchar(30) DEFAULT NULL,
  `to_status` varchar(30) NOT NULL,
  `source` enum('admin','payment','system') NOT NULL DEFAULT 'admin',
  `changed_by` int(11) DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `osh_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `osh_user_fk` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────────
-- 3. Backfill
-- ─────────────────────────────────────────────────────────────────────────
-- Orders that already exist get their current status recorded as the first
-- history entry, so the audit trail has no gap at the point the feature was
-- introduced.
INSERT INTO `order_status_history` (`order_id`, `from_status`, `to_status`, `source`, `note`, `created_at`)
SELECT `id`, NULL, `status`, 'system', 'Backfilled by migration 002', `created_at`
FROM `orders`
WHERE NOT EXISTS (
  SELECT 1 FROM `order_status_history` h WHERE h.`order_id` = `orders`.`id`
);

COMMIT;

-- ─────────────────────────────────────────────────────────────────────────
-- Promote yourself to admin (edit the email, then run it)
-- ─────────────────────────────────────────────────────────────────────────
--   UPDATE users SET role = 'admin' WHERE email = 'you@example.com';
--
-- Check:
--   SHOW COLUMNS FROM orders LIKE '%_at';          -- includes dispatched_at, delivered_at
--   SELECT * FROM order_status_history;            -- one row per existing order
--   SELECT email, role FROM users WHERE role = 'admin';
