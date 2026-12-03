ALTER TABLE `users`
    ADD COLUMN `avatar_url` VARCHAR(500) NULL AFTER `graduation_year`,
    ADD COLUMN `avatar_public_id` VARCHAR(255) NULL AFTER `avatar_url`;
