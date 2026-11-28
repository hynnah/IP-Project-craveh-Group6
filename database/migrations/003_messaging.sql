-- Craveh — Group 6 — Integrative Programming (IT 3206N)
-- Migration 003: the asynchronous messaging path.
--
-- Run ONCE against craveh_group6, AFTER 002_tracking_and_admin.sql:
--   phpMyAdmin > select craveh_group6 > Import > this file > Go
--
-- Additive. No table is dropped and no existing row is lost.

USE `craveh_group6`;

START TRANSACTION;

-- ─────────────────────────────────────────────────────────────────────────
-- 1. outbox — the transactional outbox
-- ─────────────────────────────────────────────────────────────────────────
-- The problem this solves: an order is saved to MySQL, then published to the
-- broker. Those are two different systems, so there is a moment in between.
-- If the broker is unreachable at that moment, the order exists and the event
-- does not — and nobody ever finds out.
--
-- The fix is to make recording the event part of the SAME transaction that
-- saves the order. If the order commits, the event is committed with it. A
-- separate publisher then moves rows from here to the broker and stamps
-- published_at. The broker being down becomes a delay instead of a loss.
CREATE TABLE IF NOT EXISTS `outbox` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `event_type` varchar(100) NOT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload`)),
  `published_at` timestamp NULL DEFAULT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  -- Finding the backlog is the query this table exists to serve.
  KEY `idx_unpublished` (`published_at`, `id`),
  KEY `idx_event_type` (`event_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────────
-- 2. notifications — what the worker produced
-- ─────────────────────────────────────────────────────────────────────────
-- Sending the customer their confirmation is the async task: it must happen,
-- but nobody should wait at the checkout page while it does.
--
-- UNIQUE on (order_id, channel) is the idempotency guard, for the same reason
-- webhook_events has one. The HTTP management API acknowledges a message when
-- it hands it over, and a worker can be restarted mid-batch, so "process this
-- order" must be safe to run twice. The second attempt hits the unique key
-- instead of sending a second email.
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `channel` enum('email','sms','in_app') NOT NULL DEFAULT 'email',
  `recipient` varchar(255) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `body` text DEFAULT NULL,
  `status` enum('queued','sent','failed') NOT NULL DEFAULT 'queued',
  `provider` varchar(50) DEFAULT NULL,
  `error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `sent_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_channel` (`order_id`, `channel`),
  KEY `idx_status` (`status`),
  CONSTRAINT `notifications_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `notifications_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

COMMIT;

-- Check:
--   SHOW TABLES LIKE 'outbox';          -- 1 row
--   SHOW TABLES LIKE 'notifications';   -- 1 row
--
-- After placing an order with the worker stopped, the backlog is visible:
--   SELECT id, event_type, published_at, attempts FROM outbox ORDER BY id DESC;
