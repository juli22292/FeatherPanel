<?php


declare(strict_types=1);

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Services\Updates;

use App\Config\ConfigInterface;

/**
 * Removes everything this fork added to the database, so the official FeatherPanel
 * release it is based on (UPSTREAM_VERSION) continues with its own schema and defaults.
 *
 * The host updater runs reset() through "php cli official reset" while the panel is
 * stopped and after it has written a full backup. Every step may run twice. The
 * official-switch check in deploy/fork-updater compares the result with a database
 * that only ever ran the official migrations, so a new fork migration that is missing
 * here fails the release.
 */
final class OfficialReset
{
    /** Official release this fork is based on; an older official release must never be installed. */
    public const UPSTREAM_VERSION = 'v1.6.0';

    /** Children before parents. */
    private const TABLES = [
        'featherpanel_license_panel_ips',
        'featherpanel_license_panels',
        'featherpanel_license_keys',
        'featherpanel_managed_proxies',
        'featherpanel_vm_guest_passwords',
        'featherpanel_vm_guest_setup',
        'featherpanel_subdomain_requests',
        'featherpanel_chatbot_tool_approvals',
        'featherpanel_minecraft_mods',
        'featherpanel_minecraft_installs',
    ];

    /** Shared with the former "minecraftpluginmanger" addon, which keeps using it when installed. */
    private const ADDON_TABLE = 'featherpanel_mcplugin_installed';
    private const ADDON = 'minecraftpluginmanger';

    private const MAIL_QUEUE_COLUMNS = ['template_name', 'transport', 'attempts', 'processed_at', 'failure_code'];

    /** Mail templates the official panel does not store; it would send their placeholders unfilled. */
    private const MAIL_TEMPLATES = [
        'mail_configuration_test', 'node_alert_backup_failed', 'node_alert_disk_full', 'node_alert_node_down',
        'node_alert_test', 'notification_backup_completed', 'notification_backup_failed',
        'notification_file_transfer_completed', 'notification_file_transfer_failed', 'notification_resource_limit',
        'notification_server_crashed', 'notification_storage_disconnected', 'notification_transfer_power_failed',
        'notification_vds_backup_failed', 'notification_vds_bandwidth', 'notification_vds_down',
        'notification_vds_expiring', 'notification_vds_high_cpu', 'notification_webspace_backup_completed',
        'notification_webspace_backup_failed', 'notification_webspace_install_failed', 'notification_webspace_installed',
        'notification_webspace_limit', 'notification_webspace_malware', 'security_new_login', 'server_inactive_archive',
        'server_inactive_delete', 'server_inactive_notify', 'server_inactive_suspend',
    ];

    /** Added by 2026-12-02.16.00; the official panel has these fragments built in. */
    private const MAIL_COMPONENTS = ['default_header', 'default_footer', 'support_box'];

    private const SETTINGS = [
        ConfigInterface::PANEL_LICENSE_KEY,
        ConfigInterface::PANEL_INSTALLATION_ID,
        ConfigInterface::PANEL_LICENSE_REVOKED,
        ConfigInterface::PANEL_LICENSE_SIGNING_KEY,
        ConfigInterface::PANEL_LICENSE_ISSUED,
        ConfigInterface::PANEL_LICENSE_GITHUB_TOKEN,
        ConfigInterface::PANEL_LICENSE_CONTROL_TOKEN,
        ConfigInterface::PANEL_LICENSE_REPORT_URL,
        ConfigInterface::PANEL_LICENSE_CONTROL,
        ConfigInterface::SERVER_REVERSE_PROXY_RULES,
        ConfigInterface::SERVER_REVERSE_PROXY_EDGE,
        ConfigInterface::SERVER_MINECRAFT_TOOLS,
        ConfigInterface::SERVER_MINECRAFT_CURSEFORGE_KEY,
        ConfigInterface::SUBDOMAIN_REQUEST_SPELLS,
        ConfigInterface::CHATBOT_SUBTITLE,
        ConfigInterface::CHANGELOGS_ENABLED,
        ConfigInterface::MODULE_FEATHEROS_ENABLED,
    ];

    private const TIMED_TASKS = ['kvm-guest-access', 'license-revocations'];

    /** Removed from the history so that a later return to this fork runs them again. */
    private const MIGRATIONS = [
        '2026-11-22.14.00-add-managed-reverse-proxies.sql',
        '2026-11-22.17.00-add-kvm-guest-access.sql',
        '2026-11-23.12.00-add-subdomain-requests.sql',
        '2026-11-26.12.00-add-subdomain-address-records.sql',
        '2026-11-27.00.00-panel-mail-templates.sql',
        '2026-11-27.00.05-mail-delivery-status.sql',
        '2026-11-29.18.00-chatbot-tool-approvals.sql',
        '2026-12-02.16.00-runner-mail-component-defaults.sql',
        '2026-12-22.12.00-minecraft-installed-plugins.sql',
        '2026-12-22.19.00-minecraft-tools-installs.sql',
        '2026-12-29.13.00-license-panels.sql',
    ];

    public function __construct(private readonly \PDO $pdo, private readonly string $addonsDirectory)
    {
    }

    /**
     * What the operator loses, for the confirmation page.
     *
     * @return array{reverse_proxies: int, subdomain_requests: int, address_subdomains: int, guest_access: int}
     */
    public function summary(): array
    {
        return [
            'reverse_proxies' => $this->count('featherpanel_managed_proxies'),
            'subdomain_requests' => $this->count('featherpanel_subdomain_requests', "status = 'pending'"),
            'address_subdomains' => $this->count('featherpanel_subdomain_manager_subdomains', "record_type IN ('A', 'AAAA')"),
            'guest_access' => $this->count('featherpanel_vm_guest_passwords'),
        ];
    }

    public function reset(): void
    {
        $tables = self::TABLES;
        if (!is_dir($this->addonsDirectory . '/' . self::ADDON)) {
            $tables[] = self::ADDON_TABLE;
        }
        foreach ($tables as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
        $this->pdo->exec('ALTER TABLE featherpanel_allocations DROP INDEX IF EXISTS managed_proxy_allocation_owner');
        $this->pdo->exec('ALTER TABLE featherpanel_mail_queue '
            . implode(', ', array_map(static fn (string $column): string => "DROP COLUMN IF EXISTS `{$column}`", self::MAIL_QUEUE_COLUMNS)));

        $this->pdo->exec("UPDATE featherpanel_chatbot_conversations SET scope = 'server' WHERE scope = 'legacy'");
        $this->pdo->exec("ALTER TABLE featherpanel_chatbot_conversations
            MODIFY COLUMN `scope` ENUM('server', 'vds', 'webspace', 'dashboard') NOT NULL DEFAULT 'server'");

        // Existing A/AAAA subdomains stay usable and can still be deleted in the official panel.
        if ($this->count('featherpanel_subdomain_manager_subdomains', "record_type IN ('A', 'AAAA')") === 0) {
            $this->pdo->exec("ALTER TABLE featherpanel_subdomain_manager_subdomains
                MODIFY COLUMN record_type ENUM('CNAME', 'SRV') NOT NULL DEFAULT 'CNAME'");
        }

        $this->delete('featherpanel_mail_templates', 'name', self::MAIL_TEMPLATES);
        $this->delete('featherpanel_mail_components', 'slug', self::MAIL_COMPONENTS);
        $this->delete('featherpanel_settings', 'name', self::SETTINGS);
        $this->delete('featherpanel_timed_tasks', 'task_name', self::TIMED_TASKS);
        $this->delete('featherpanel_migrations', 'script', self::MIGRATIONS);
    }

    private function count(string $table, string $where = '1 = 1'): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM `{$table}` WHERE {$where}")->fetchColumn();
    }

    /** @param list<string> $values */
    private function delete(string $table, string $column, array $values): void
    {
        $statement = $this->pdo->prepare(
            "DELETE FROM `{$table}` WHERE `{$column}` IN (" . implode(', ', array_fill(0, count($values), '?')) . ')'
        );
        $statement->execute($values);
    }
}
