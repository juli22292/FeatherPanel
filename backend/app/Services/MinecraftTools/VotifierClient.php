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

namespace App\Services\MinecraftTools;

/** Sends a test vote the way voting sites do. */
final class VotifierClient
{
    private const TIMEOUT = 5;

    /**
     * @param string $token Votifier v2 token; empty uses v1 with $publicKey
     *
     * @throws VotifierException with a reason the user can act on
     */
    public static function vote(string $host, int $port, string $player, string $service, string $publicKey, string $token): string
    {
        $socket = @stream_socket_client('tcp://' . (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port, $code, $error, self::TIMEOUT);
        if ($socket === false) {
            throw new VotifierException('unreachable');
        }
        stream_set_timeout($socket, self::TIMEOUT);
        try {
            $greeting = trim((string) fgets($socket, 256));
            if (!str_starts_with($greeting, 'VOTIFIER')) {
                throw new VotifierException('no_votifier');
            }
            $parts = explode(' ', $greeting);
            $challenge = $parts[2] ?? '';
            if ($token !== '') {
                if ($challenge === '') {
                    throw new VotifierException('no_v2');
                }
                self::send($socket, self::v2Message($player, $service, $token, $challenge, (int) (microtime(true) * 1000)));
                $answer = json_decode(trim((string) fgets($socket, 4096)), true);
                if (($answer['status'] ?? '') !== 'ok') {
                    throw new VotifierException(is_array($answer) ? 'rejected' : 'no_answer');
                }

                return 'v2';
            }
            self::send($socket, self::v1Message($player, $service, $publicKey, time()));
            // v1 does not answer; NuVotifier only says so when it could not read the vote.
            $answer = json_decode(trim((string) fgets($socket, 4096)), true);
            if (is_array($answer) && ($answer['status'] ?? 'ok') !== 'ok') {
                throw new VotifierException('rejected');
            }

            return 'v1';
        } finally {
            fclose($socket);
        }
    }

    public static function v1Message(string $player, string $service, string $publicKey, int $time): string
    {
        $body = preg_replace('/-----[^-]+-----|\s+/', '', $publicKey) ?? '';
        $key = @openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split($body, 64, "\n") . '-----END PUBLIC KEY-----');
        if ($body === '' || $key === false || !openssl_public_encrypt(implode("\n", ['VOTE', $service, $player, '127.0.0.1', $time, '']), $encrypted, $key)) {
            throw new VotifierException('bad_key');
        }

        return $encrypted;
    }

    public static function v2Message(string $player, string $service, string $token, string $challenge, int $time): string
    {
        $payload = json_encode([
            'serviceName' => $service,
            'username' => $player,
            'address' => '127.0.0.1',
            'timestamp' => $time,
            'challenge' => $challenge,
        ], JSON_THROW_ON_ERROR);
        $message = json_encode([
            'payload' => $payload,
            'signature' => base64_encode(hash_hmac('sha256', $payload, $token, true)),
        ], JSON_THROW_ON_ERROR);

        return pack('nn', 0x733A, strlen($message)) . $message;
    }

    /** @param resource $socket */
    private static function send($socket, string $data): void
    {
        if (@fwrite($socket, $data) !== strlen($data)) {
            throw new VotifierException('no_answer');
        }
    }
}
