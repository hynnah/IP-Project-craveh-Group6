-- Craveh — Group 6 — Integrative Programming (IT 3206N)
-- Migration 004: repair three broken menu images.
--
-- Run ONCE against craveh_group6, after 003_messaging.sql:
--   phpMyAdmin > select craveh_group6 > Import > this file > Go

USE `craveh_group6`;

-- These three rows pointed at `../uploads/menu/…`, where the original Craveh
-- admin panel stored its uploads. That folder is gitignored (runtime uploads
-- are nobody else's business) and was never part of this repository, so the
-- images rendered as broken on every fresh clone.
--
-- The photos now live in assets/images/menu/, which IS tracked, so the menu
-- looks the same on every machine. Runtime uploads through the admin panel
-- still go to uploads/menu/ and are still ignored — the two cases are
-- genuinely different and now have different homes.

UPDATE `menu_items` SET `image_url` = 'assets/images/menu/chicken-wings.jpg'  WHERE `id` = 4;
UPDATE `menu_items` SET `image_url` = 'assets/images/menu/fish-and-chips.jpg' WHERE `id` = 6;
UPDATE `menu_items` SET `image_url` = 'assets/images/menu/kinilaw.jpg'        WHERE `id` = 30;

-- Check — should return three rows and no '../uploads/' paths:
--   SELECT id, name, image_url FROM menu_items WHERE id IN (4, 6, 30);
--   SELECT COUNT(*) FROM menu_items WHERE image_url LIKE '../uploads/%';  -- 0
