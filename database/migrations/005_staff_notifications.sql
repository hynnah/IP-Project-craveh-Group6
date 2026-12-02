-- Craveh — Group 6 — Integrative Programming (IT 3206N)
-- Migration 005: let one order notify more than one person.
--
-- Run ONCE against craveh_group6, after 004_fix_menu_images.sql:
--   phpMyAdmin > select craveh_group6 > Import > this file > Go

USE `craveh_group6`;

START TRANSACTION;

-- `audience` records who a notification was for. The customer is told their
-- order was received; the kitchen is told an order has arrived. Same event,
-- two readers, two different messages.
ALTER TABLE `notifications`
  ADD COLUMN `audience` enum('customer','staff') NOT NULL DEFAULT 'customer' AFTER `user_id`;

-- The old unique key was (order_id, channel), which was right while an order
-- produced exactly one email. It is wrong now: it would let the customer be
-- emailed and then reject every member of staff as a duplicate.
--
-- Adding the recipient to the key keeps the property that matters — the same
-- person is never emailed twice about the same order — while allowing one
-- order to reach several people. The guard still works on a worker restart,
-- because the key describes the pairing, not the count.
ALTER TABLE `notifications`
  DROP INDEX `uq_order_channel`,
  ADD UNIQUE KEY `uq_order_recipient_channel` (`order_id`, `recipient`, `channel`);

COMMIT;

-- Check:
--   SHOW INDEX FROM notifications WHERE Key_name = 'uq_order_recipient_channel';
--   SHOW COLUMNS FROM notifications LIKE 'audience';
--
-- After an order with at least one admin account configured:
--   SELECT order_id, audience, recipient, status FROM notifications ORDER BY id DESC;
