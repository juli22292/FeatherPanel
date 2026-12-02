<?php

namespace App\Services\Chatbot;

use App\App;
use App\Chat\Server;
use App\Chat\Database;
use App\Chat\VmInstance;
use App\Chat\WebSpace;
use App\Helpers\VmGateway;
use App\Helpers\ModuleGate;
use App\Helpers\ServerGateway;
use App\Services\Chatbot\Tools\ToolHandler;
use App\Services\Chatbot\Tools\VdsToolHandler;
use App\Services\Chatbot\Tools\WebSpaceToolHandler;
use App\Services\Chatbot\Tools\WebSpace\WebSpaceToolAccess;

/** An AI turn may propose a write. Only a separate authenticated decision can execute it. */
final class ToolApproval
{
    private const READ_ONLY = [
        'get_server_activities', 'get_database_credentials', 'get_server_status',
        'get_server_schedules', 'get_server_backups', 'get_subdomains',
        'get_server_allocations', 'get_server_subusers', 'get_server_firewall_rules',
        'get_server_proxies', 'get_server_imports', 'get_server_startup',
        'get_schedule_tasks', 'get_server_details', 'get_files', 'get_file_content',
        'get_vds_details', 'get_vds_status', 'get_vds_backups', 'get_vds_activities',
        'get_vds_networking', 'get_vds_subusers', 'search_knowledgebase',
        'get_knowledgebase_article', 'list_knowledgebase_categories',
    ];
    private const WEBSPACE_READS = [
        'get_webspace_details', 'get_webspace_status', 'list_dns_zones', 'list_dns_records',
        'get_waf_overview', 'get_waf_settings', 'list_schedules', 'list_backups',
        'list_files', 'get_file_content', 'get_app_deploy_config',
    ];
    private const VDS_WRITES = ['vds_power_action', 'create_vds_backup', 'delete_vds_backup', 'restore_vds_backup'];

    public static function dispatch(
        ToolHandler|VdsToolHandler|WebSpaceToolHandler $handler,
        array $call,
        array $user,
        array $pageContext,
        ?int $conversation,
    ): array {
        $tool = $call['tool'];
        $webSpace = $handler instanceof WebSpaceToolHandler;
        if (in_array($tool, $webSpace ? self::WEBSPACE_READS : self::READ_ONLY, true)) {
            return $handler->executeTool($tool, $call['params'], $user, $pageContext);
        }
        if (!$conversation || !isset($handler->getAvailableTools()[$tool])) {
            return ['success' => false, 'data' => null, 'error' => 'This tool is not available for approval in this conversation.'];
        }

        try {
            self::propose($conversation, $user, $tool, $call['params'], $pageContext, $webSpace);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'data' => null, 'error' => $e->getMessage()];
        }

        return ['success' => false, 'data' => null, 'error' => null, 'approval_required' => true];
    }

    private static function propose(int $conversation, array $user, string $tool, array $params, array $pageContext, bool $webSpace): void
    {
        // A proposal pins a resource ID. Executing it never searches for a similar name
        // or falls back to the page that happens to be open at decision time.
        if ($webSpace) {
            $access = WebSpaceToolAccess::resolve($params, $user, $pageContext);
            if (!$access['ok']) {
                throw new \InvalidArgumentException($access['error']);
            }
            $params['uuid'] = $access['uuid'];
            unset($params['uuid_short']);
            $space = $access['space'];
            $target = ($space['domain'] ?? $space['name'] ?? 'WebSpace') . ' (' . $access['uuid'] . ')';
            $identity = ['webspace_id' => (int) $space['id'], 'node_id' => (int) $space['web_node_id']];
        } elseif (in_array($tool, self::VDS_WRITES, true)) {
            $id = filter_var($params['instance_id'] ?? $pageContext['vdsInstance']['id'] ?? null, FILTER_VALIDATE_INT);
            $vm = $id > 0 ? VmInstance::getById($id) : null;
            if (!$vm || !VmGateway::canUserAccessVmInstance($user['uuid'], $id)) {
                throw new \InvalidArgumentException('Select an accessible virtual server to propose this action.');
            }
            $params['instance_id'] = $id;
            $target = ($vm['hostname'] ?: 'VDS') . ' (#' . $id . ')';
            $identity = ['vmid' => (int) $vm['vmid'], 'node_id' => (int) $vm['vm_node_id']];
        } else {
            $identifier = $params['server_uuid'] ?? $params['server_name'] ?? $pageContext['server']['uuidShort'] ?? null;
            if (!is_string($identifier) || $identifier === '' || strlen($identifier) > 255) {
                throw new \InvalidArgumentException('Specify which server to change.');
            }
            $server = Server::getServerByUuid($identifier) ?? Server::getServerByUuidShort($identifier);
            if (!$server && !isset($params['server_uuid'])) {
                $query = Database::getPdoConnection()->prepare('SELECT uuid, name FROM featherpanel_servers
                    WHERE owner_id = ? AND name = ? LIMIT 2');
                $query->execute([$user['id'], $identifier]);
                $matches = $query->fetchAll(\PDO::FETCH_ASSOC);
                $server = count($matches) === 1 ? $matches[0] : null;
            }
            if (!$server || !ServerGateway::canUserAccessServer($user['uuid'], $server['uuid'])) {
                throw new \InvalidArgumentException('Specify one accessible server by its exact name or UUID.');
            }
            $params['server_uuid'] = $server['uuid'];
            unset($params['server_name']);
            $target = $server['name'] . ' (' . $server['uuid'] . ')';
            $identity = null;
        }

        $payload = json_encode(['params' => $params, 'identity' => $identity, 'webspace' => $webSpace], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($payload) > 1024 * 1024) {
            throw new \InvalidArgumentException('This action is too large for an approval. Split it into smaller changes.');
        }

        self::expirePending();
        $db = Database::getPdoConnection();
        $insert = $db->prepare('INSERT INTO featherpanel_chatbot_tool_approvals
            (id, conversation_id, tool, target, payload, created_at, expires_at)
            SELECT :id, c.id, :tool, :target, :payload, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 15 MINUTE
            FROM featherpanel_chatbot_conversations c WHERE c.id = :conversation AND c.user_uuid = :user');
        $insert->execute([
            'id' => bin2hex(random_bytes(16)), 'tool' => $tool, 'target' => mb_substr($target, 0, 255),
            'payload' => App::getInstance(true)->encryptValue($payload), 'conversation' => $conversation, 'user' => $user['uuid'],
        ]);
        if ($insert->rowCount() !== 1) {
            throw new \InvalidArgumentException('The conversation for this approval is unavailable.');
        }
    }

    public static function listFor(int $conversation, string $uuid): array
    {
        self::expirePending();
        $query = Database::getPdoConnection()->prepare('SELECT a.id, a.tool, a.target, a.status
            FROM featherpanel_chatbot_tool_approvals a
            JOIN featherpanel_chatbot_conversations c ON c.id = a.conversation_id
            WHERE c.id = ? AND c.user_uuid = ? ORDER BY a.created_at DESC, a.id DESC LIMIT 12');
        $query->execute([$conversation, $uuid]);

        return array_reverse($query->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function details(string $id, string $uuid): ?array
    {
        $row = self::find($id, $uuid);
        if (!$row || $row['status'] !== 'pending') {
            return null;
        }

        return ['params' => self::payload($row)['params']];
    }

    public static function decide(string $id, array $user, bool $approve): ?string
    {
        $row = self::find($id, $user['uuid']);
        if (!$row) {
            return null;
        }
        $db = Database::getPdoConnection();
        $claim = $db->prepare("UPDATE featherpanel_chatbot_tool_approvals a
            JOIN featherpanel_chatbot_conversations c ON c.id = a.conversation_id
            SET a.status = ?, a.payload = NULL
            WHERE a.id = ? AND c.user_uuid = ? AND a.status = 'pending' AND a.expires_at > UTC_TIMESTAMP()");
        $claim->execute([$approve ? 'executing' : 'rejected', $id, $user['uuid']]);
        if ($claim->rowCount() !== 1) {
            return self::find($id, $user['uuid'])['status'] ?? null;
        }
        if (!$approve) {
            return 'rejected';
        }

        $status = 'failed';
        try {
            $payload = self::payload($row);
            $params = $payload['params'];
            if ($payload['webspace'] ?? false) {
                if (!ModuleGate::isEnabled(ModuleGate::WEB)) {
                    return $status;
                }
                $space = WebSpace::getByUuid($params['uuid']);
                if (!$space || $payload['identity'] !== ['webspace_id' => (int) $space['id'], 'node_id' => (int) $space['web_node_id']]) {
                    return $status;
                }
                $handler = new WebSpaceToolHandler();
            } elseif (in_array($row['tool'], self::VDS_WRITES, true)) {
                $vm = VmInstance::getById((int) $params['instance_id']);
                if (!$vm || $payload['identity'] !== ['vmid' => (int) $vm['vmid'], 'node_id' => (int) $vm['vm_node_id']]) {
                    return $status;
                }
                $handler = new VdsToolHandler();
            } else {
                if (!Server::getServerByUuid($params['server_uuid'])) {
                    return $status;
                }
                $handler = new ToolHandler();
            }

            // The original tool checks the actor's live access and action-specific permission.
            $result = $handler->executeTool($row['tool'], $params, $user);
            if (($result['success'] ?? false) && ($result['data']['success'] ?? true)) {
                $status = 'succeeded';
            }
        } catch (\Throwable) {
            App::getInstance(true)->getLogger()->warning('Chat tool approval could not execute: ' . $id);
        } finally {
            $db->prepare("UPDATE featherpanel_chatbot_tool_approvals SET status = ? WHERE id = ? AND status = 'executing'")
                ->execute([$status, $id]);
        }

        return $status;
    }

    private static function find(string $id, string $uuid): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            return null;
        }
        self::expirePending();
        $query = Database::getPdoConnection()->prepare('SELECT a.* FROM featherpanel_chatbot_tool_approvals a
            JOIN featherpanel_chatbot_conversations c ON c.id = a.conversation_id WHERE a.id = ? AND c.user_uuid = ?');
        $query->execute([$id, $uuid]);

        return $query->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private static function payload(array $row): array
    {
        return json_decode(App::getInstance(true)->decryptValue($row['payload']), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function expirePending(): void
    {
        Database::getPdoConnection()->exec("UPDATE featherpanel_chatbot_tool_approvals SET status = 'expired', payload = NULL
            WHERE status = 'pending' AND expires_at <= UTC_TIMESTAMP()");
    }
}
