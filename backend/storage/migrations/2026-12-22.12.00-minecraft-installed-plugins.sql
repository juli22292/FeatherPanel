-- Plugins installed through the built-in Minecraft Plugin Manager. Same table as the former
-- "minecraftpluginmanger" addon, so panels that used the addon keep their installed plugins.
CREATE TABLE IF NOT EXISTS `featherpanel_mcplugin_installed` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`server_uuid` VARCHAR(36) NOT NULL COMMENT 'Short UUID of the server',
	`provider` VARCHAR(50) NOT NULL,
	`plugin_id` VARCHAR(255) NOT NULL,
	`version_id` VARCHAR(255) NOT NULL,
	`plugin_name` VARCHAR(255) NOT NULL,
	`version_name` VARCHAR(255) NOT NULL,
	`file_path` VARCHAR(500) NOT NULL,
	`installed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `idx_server_uuid` (`server_uuid`),
	KEY `idx_provider_plugin` (`provider`, `plugin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
