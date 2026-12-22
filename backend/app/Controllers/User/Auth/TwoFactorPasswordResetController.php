<?php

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

namespace App\Controllers\User\Auth;

use App\App;
use App\Chat\User;
use App\Chat\Activity;
use App\Helpers\ApiResponse;
use App\Helpers\TotpVerifier;
use OpenApi\Attributes as OA;
use App\Helpers\CaptchaHelper;
use App\Config\ConfigInterface;
use App\Helpers\TwoFactorResetGuard;
use App\CloudFlare\CloudFlareRealIP;
use App\Plugins\Events\Events\AuthEvent;
use App\Helpers\PasswordResetTokenHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'TwoFactorPasswordResetRequest',
    type: 'object',
    required: ['email', 'code'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255, description: 'User email address'),
        new OA\Property(property: 'code', type: 'string', minLength: 6, maxLength: 6, description: '6-digit TOTP code'),
        new OA\Property(property: 'turnstile_token', type: 'string', description: 'Captcha token (required if a captcha is enabled)'),
    ]
)]
#[OA\Schema(
    schema: 'TwoFactorPasswordResetResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'token', type: 'string', description: 'Single-use token for PUT /api/user/auth/reset-password'),
        new OA\Property(property: 'expires_in', type: 'integer', description: 'Seconds until the token expires'),
    ]
)]
class TwoFactorPasswordResetController
{
    /** The user continues straight away, so this is much shorter than the emailed link. */
    private const TOKEN_TTL_SECONDS = 600;

    /** Every answer that depends on the account takes at least this long. */
    private const MIN_RESPONSE_NS = 200_000_000;

    #[OA\Post(
        path: '/api/user/auth/forgot-password/two-factor',
        summary: 'Request password reset with an authenticator code',
        description: 'Exchange the email address and a current authenticator code for a short-lived password reset token. Unknown addresses, accounts without 2FA, accounts with admin permissions and wrong codes get the same answer.',
        tags: ['User - Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorPasswordResetRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Code accepted, reset token issued',
                content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorPasswordResetResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or malformed fields, captcha failed, or the code could not be accepted (TWO_FACTOR_RESET_FAILED)'),
            new OA\Response(response: 429, description: 'Too many attempts for this address (TWO_FACTOR_RESET_LOCKED), whether or not it has an account'),
        ]
    )]
    public function post(Request $request): Response
    {
        $startedAt = hrtime(true);
        $config = App::getInstance(true)->getConfig();
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];
        $ip = CloudFlareRealIP::getRealIP();

        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') == 'true') {
            $captcha = $data['turnstile_token'] ?? null;
            if (!is_string($captcha) || trim($captcha) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED');
            }
            if (!CaptchaHelper::validate($captcha, $ip)) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED');
            }
        }

        $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
        $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';
        if ($email === '' || $code === '') {
            return ApiResponse::error('Missing required fields: email, code', 'MISSING_REQUIRED_FIELDS');
        }
        if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::error('Invalid email address', 'INVALID_EMAIL_ADDRESS');
        }
        if (!preg_match('/^\d{6}$/D', $code)) {
            return ApiResponse::error('Code must be exactly 6 digits', 'INVALID_CODE_FORMAT');
        }

        // Counted per address before the account is even looked up.
        $retryAfter = TwoFactorResetGuard::reserve($email);
        if ($retryAfter > 0) {
            return ApiResponse::error(
                'Too many attempts. Try again later or request a reset link by email.',
                'TWO_FACTOR_RESET_LOCKED',
                429,
                ['retry_after' => $retryAfter]
            );
        }

        $user = User::getUserByEmail($email);
        $token = TwoFactorResetGuard::isEligible($user) ? $this->issueToken($user, $code) : null;
        if ($token === null) {
            $this->emitFailure($email, $ip);
            self::padResponseTiming($startedAt);

            return ApiResponse::error(
                'The code could not be accepted. Check the email address and code, or request a reset link by email.',
                'TWO_FACTOR_RESET_FAILED'
            );
        }

        TwoFactorResetGuard::clear($email);
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'forgot_password',
            'context' => 'User requested password reset with an authenticator code',
            'ip_address' => $ip,
        ]);

        return ApiResponse::success(['token' => $token, 'expires_in' => self::TOKEN_TTL_SECONDS], 'Code accepted', 200);
    }

    /**
     * Check the code (which also burns it) and store a reset token like the emailed link does.
     */
    private function issueToken(array $user, string $code): ?string
    {
        if (!TotpVerifier::verify($user, $code)) {
            return null;
        }
        $token = PasswordResetTokenHelper::issueToken(self::TOKEN_TTL_SECONDS);
        $stored = User::updateUser($user['uuid'], [
            'mail_verify' => PasswordResetTokenHelper::mailVerifyForNewRequest($user['mail_verify'] ?? null, $token),
        ]);

        return $stored ? $token : null;
    }

    private function emitFailure(string $email, string $ip): void
    {
        global $eventManager;
        if (isset($eventManager)) {
            $eventManager->emit(
                AuthEvent::onAuthForgotPasswordFailed(),
                [
                    'email' => $email,
                    'reason' => 'TWO_FACTOR_RESET_FAILED',
                    'ip_address' => $ip,
                ]
            );
        }
    }

    private static function padResponseTiming(int $startedAt): void
    {
        $remaining = self::MIN_RESPONSE_NS - (hrtime(true) - $startedAt);
        if ($remaining > 0) {
            usleep(intdiv($remaining, 1000));
        }
    }
}
