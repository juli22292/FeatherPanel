<?php

namespace App\Controllers\User;

use App\App;
use App\Config\ConfigInterface;
use App\Helpers\ApiResponse;
use App\Middleware\AuthMiddleware;
use App\Services\Chatbot\ToolApproval;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ChatToolApprovalController
{
    public function index(Request $request, int $conversation): Response
    {
        $user = $request->attributes->get('user');

        return self::privateResponse(['approvals' => ToolApproval::listFor($conversation, $user['uuid'])]);
    }

    public function show(Request $request, string $id): Response
    {
        $user = $request->attributes->get('user');
        $details = ToolApproval::details($id, $user['uuid']);

        return $details === null ? self::notFound() : self::privateResponse($details);
    }

    public function decide(Request $request, string $id): Response
    {
        $user = $request->attributes->get('user');
        if (!AuthMiddleware::isSessionAuth($request)) {
            return ApiResponse::error('A panel session is required to decide an approval.', 'PERMISSION_DENIED', 403);
        }
        $data = json_decode($request->getContent(), true);
        $decision = $data['decision'] ?? '';
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return ApiResponse::error('Invalid approval decision.', 'INVALID_REQUEST', 400);
        }
        if ($decision === 'approve' && App::getInstance(true)->getConfig()->getSetting(ConfigInterface::CHATBOT_ENABLED, 'true') !== 'true') {
            return ApiResponse::error('The AI chatbot is disabled.', 'CHATBOT_DISABLED', 403);
        }
        $status = ToolApproval::decide($id, $user, $decision === 'approve');

        return $status === null ? self::notFound() : self::privateResponse(['status' => $status]);
    }

    private static function notFound(): Response
    {
        return ApiResponse::error('Approval unavailable.', 'NOT_FOUND', 404);
    }

    private static function privateResponse(array $data): Response
    {
        $response = ApiResponse::success($data);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
