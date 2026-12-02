<?php

declare(strict_types=1);

use App\App;
use App\Chat\User;
use App\Chat\Database;
use App\Chat\ChatConversation;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\ToolApproval;
use App\Services\Chatbot\ChatbotRuntime;
use App\Services\Chatbot\Tools\VdsToolHandler;
use App\Services\Chatbot\Tools\WebSpaceToolHandler;

final class ChatToolApprovalTest extends TestCase
{
    public function testToolJsonRetainsFileContentsWithQuotesAndBraces(): void
    {
        $params = ['path' => 'main.py', 'content' => "print('}')\nif value:\n    print(\"{\\\"foo\\\":1}\")\n"];
        $response = 'TOOL_CALL: write_file ' . json_encode($params, JSON_THROW_ON_ERROR) . "\nOne change.";
        self::assertSame([['tool' => 'write_file', 'params' => $params]], ChatbotRuntime::parseToolCalls($response));
        self::assertSame('One change.', trim(ChatbotRuntime::removeToolCalls($response)));
    }

    public function testWebSpaceChangesAreProposedForTheExactWebSpace(): void
    {
        $app = App::getInstance(false, true, true);
        $db = Database::getPdoConnection();
        $uuid = 'b6f6403b-7d25-42ee-9d6c-055092c0063a';
        $spaceUuid = 'c8c0deab-1744-422f-ad94-7af1a0c27e9f';
        $location = null;
        try {
            User::createUser([
                'uuid' => $uuid, 'username' => 'webapprovaltest', 'email' => 'web-approval@example.test',
                'first_name' => 'Web', 'last_name' => 'Test', 'role_id' => 4,
                'password' => password_hash('fixture', PASSWORD_DEFAULT),
                'remember_token' => bin2hex(random_bytes(16)), 'avatar' => 'https://example.test/avatar',
            ]);
            $user = User::getUserByUuid($uuid);
            self::assertIsArray($user);
            $conversation = ChatConversation::createConversation(['user_uuid' => $uuid, 'title' => 'WebSpace approval', 'scope' => 'webspace']);
            self::assertIsInt($conversation);

            $db->exec("INSERT INTO featherpanel_locations (name) VALUES ('WebSpace approval fixture')");
            $location = (int) $db->lastInsertId();
            $db->prepare("INSERT INTO featherpanel_web_nodes (uuid, name, location_id, fqdn, daemon_token_id, daemon_token)
                VALUES ('4134e6f4-4c4a-48c6-9aa9-807e8a2c2bf4', 'Fixture', ?, '127.0.0.1', ?, ?)")
                ->execute([$location, $app->encryptValue('fixture-token-id'), $app->encryptValue('fixture-token')]);
            $node = (int) $db->lastInsertId();
            $plate = (int) $db->query('SELECT id FROM featherpanel_webplates ORDER BY id LIMIT 1')->fetchColumn();
            self::assertGreaterThan(0, $plate);
            $db->prepare("INSERT INTO featherpanel_webspaces (uuid, uuid_short, name, web_node_id, webplate_id, owner_id)
                VALUES (?, 'c8c0deab', 'Approval test WebSpace', ?, ?, ?)")
                ->execute([$spaceUuid, $node, $plate, $user['id']]);

            $result = ToolApproval::dispatch(new WebSpaceToolHandler(), [
                'tool' => 'renew_ssl',
                'params' => ['uuid_short' => 'c8c0deab'],
            ], $user, [], $conversation);
            self::assertTrue($result['approval_required']);
            $approval = ToolApproval::listFor($conversation, $uuid)[0];
            self::assertStringContainsString('Approval test WebSpace', $approval['target']);
            self::assertSame(['uuid' => $spaceUuid], ToolApproval::details($approval['id'], $uuid)['params']);
            self::assertSame('rejected', ToolApproval::decide($approval['id'], $user, false));
        } finally {
            if ($location) {
                $db->prepare('DELETE FROM featherpanel_locations WHERE id = ?')->execute([$location]);
            }
            $db->prepare('DELETE FROM featherpanel_users WHERE uuid = ?')->execute([$uuid]);
        }
    }

    public function testVdsToolRunsOnlyForAnOwnedUnexpiredApprovalAndAtMostOnce(): void
    {
        $app = App::getInstance(false, true, true);
        $db = Database::getPdoConnection();
        $uuid = '82c070d8-c6d9-4521-acde-877b151199d1';
        $location = null;
        $instance = null;
        try {
            User::createUser([
                'uuid' => $uuid, 'username' => 'approvaltest', 'email' => 'approval-test@example.test',
                'first_name' => 'Tool', 'last_name' => 'Test', 'role_id' => 4,
                'password' => password_hash('fixture', PASSWORD_DEFAULT),
                'remember_token' => bin2hex(random_bytes(16)), 'avatar' => 'https://example.test/avatar',
            ]);
            $user = User::getUserByUuid($uuid);
            self::assertIsArray($user);
            $conversation = ChatConversation::createConversation(['user_uuid' => $uuid, 'title' => 'Approval test']);
            self::assertIsInt($conversation);
            $db->exec("INSERT INTO featherpanel_locations (name) VALUES ('Approval fixture')");
            $location = (int) $db->lastInsertId();
            $db->prepare("INSERT INTO featherpanel_vm_nodes (name, location_id, fqdn, port, user, token_id, secret)
                VALUES ('Fixture', ?, '127.0.0.1', 8447, 'fixture@test', ?, ?)")
                ->execute([$location, $app->encryptValue('token'), $app->encryptValue('fixture')]);
            $node = (int) $db->lastInsertId();
            $db->prepare("INSERT INTO featherpanel_vm_instances
                (vmid, vm_node_id, pve_node, user_uuid, hostname, vm_type, status)
                VALUES (408, ?, 'fixture', ?, 'Approval test VDS', 'lxc', 'running')")->execute([$node, $uuid]);
            $instance = (int) $db->lastInsertId();
            $handler = new VdsToolHandler();
            $call = ['tool' => 'vds_power_action', 'params' => ['instance_id' => $instance, 'action' => 'reboot']];
            $result = ToolApproval::dispatch($handler, $call, $user, [], $conversation);
            self::assertTrue($result['approval_required']);
            $tasks = $db->prepare("SELECT COUNT(*) FROM featherpanel_vm_tasks WHERE instance_id = ? AND task_type = 'power'");
            $tasks->execute([$instance]);
            self::assertSame(0, (int) $tasks->fetchColumn());
            $id = ToolApproval::listFor($conversation, $uuid)[0]['id'];
            self::assertSame($call['params'], ToolApproval::details($id, $uuid)['params']);
            self::assertNull(ToolApproval::details($id, 'someone-else'));
            self::assertNull(ToolApproval::decide($id, ['uuid' => 'someone-else'], true));
            self::assertSame('succeeded', ToolApproval::decide($id, $user, true));
            self::assertSame('succeeded', ToolApproval::decide($id, $user, true));
            self::assertNull(ToolApproval::details($id, $uuid));

            ToolApproval::dispatch($handler, $call, $user, [], $conversation);
            $pending = array_values(array_filter(ToolApproval::listFor($conversation, $uuid), static fn ($row) => $row['status'] === 'pending'));
            self::assertCount(1, $pending);
            self::assertSame('rejected', ToolApproval::decide($pending[0]['id'], $user, false));
            ToolApproval::dispatch($handler, $call, $user, [], $conversation);
            $pending = array_values(array_filter(ToolApproval::listFor($conversation, $uuid), static fn ($row) => $row['status'] === 'pending'));
            $db->prepare('UPDATE featherpanel_chatbot_tool_approvals SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = ?')->execute([$pending[0]['id']]);
            self::assertSame('expired', ToolApproval::decide($pending[0]['id'], $user, true));
            $tasks->execute([$instance]);
            self::assertSame(1, (int) $tasks->fetchColumn());
        } finally {
            if ($instance) {
                $db->prepare('DELETE FROM featherpanel_vm_tasks WHERE instance_id = ?')->execute([$instance]);
                $db->prepare('DELETE FROM featherpanel_vm_instances WHERE id = ?')->execute([$instance]);
            }
            if ($location) {
                $db->prepare('DELETE FROM featherpanel_locations WHERE id = ?')->execute([$location]);
            }
            $db->prepare('DELETE FROM featherpanel_users WHERE uuid = ?')->execute([$uuid]);
        }
    }
}
