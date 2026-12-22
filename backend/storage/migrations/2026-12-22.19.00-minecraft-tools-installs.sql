-- Server versions and modpacks installed through the built-in Minecraft tools (history and running jobs).
CREATE TABLE IF NOT EXISTS `featherpanel_minecraft_installs` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`server_id` INT(11) NOT NULL,
	`kind` VARCHAR(20) NOT NULL COMMENT 'version or modpack',
	`source` VARCHAR(50) NOT NULL COMMENT 'Server software or modpack site',
	`project_id` VARCHAR(255) NOT NULL DEFAULT '',
	`version_id` VARCHAR(255) NOT NULL,
	`name` VARCHAR(255) NOT NULL,
	`version_name` VARCHAR(255) NOT NULL,
	`minecraft_version` VARCHAR(50) NOT NULL DEFAULT '',
	`loader` VARCHAR(50) NOT NULL DEFAULT '',
	`status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending, installing, finished, installed, failed, replaced or removed',
	`error` VARCHAR(500) NULL DEFAULT NULL,
	`plan` LONGTEXT NULL DEFAULT NULL COMMENT 'Install container of a running job',
	`files` LONGTEXT NULL DEFAULT NULL COMMENT 'JSON list of the downloaded files',
	`skipped` LONGTEXT NULL DEFAULT NULL COMMENT 'JSON list of files that have to be added by hand',
	`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `minecraft_installs_server_kind` (`server_id`, `kind`),
	CONSTRAINT `minecraft_installs_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mods installed through the built-in Minecraft Mod Manager.
CREATE TABLE IF NOT EXISTS `featherpanel_minecraft_mods` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`server_id` INT(11) NOT NULL,
	`source` VARCHAR(50) NOT NULL,
	`project_id` VARCHAR(255) NOT NULL,
	`version_id` VARCHAR(255) NOT NULL,
	`name` VARCHAR(255) NOT NULL,
	`version_name` VARCHAR(255) NOT NULL,
	`file` VARCHAR(255) NOT NULL,
	`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `minecraft_mods_server_file` (`server_id`, `file`),
	CONSTRAINT `minecraft_mods_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
