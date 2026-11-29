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

namespace App\Services\Chatbot;

use App\Config\ConfigFactory;
use App\Config\ConfigInterface;

class ChatbotRuntime
{
    public static function branding(?ConfigFactory $config): array
    {
        $panel = trim((string) $config?->getSetting(ConfigInterface::APP_NAME, ConfigInterface::PANEL_BRAND))
            ?: ConfigInterface::PANEL_BRAND;
        $assistant = trim((string) $config?->getSetting(ConfigInterface::CHATBOT_DISPLAY_NAME, ''))
            ?: $panel . ' AI';

        return [$panel, $assistant];
    }

    public static function brandPrompt(string $prompt, ConfigFactory $config): string
    {
        [$panel, $assistant] = self::branding($config);

        return strtr($prompt, ['{{assistant_name}}' => $assistant, '{{panel_name}}' => $panel]);
    }

    public static function emit(?callable $emit, string $type, array $payload = []): void
    {
        if ($emit === null) {
            return;
        }

        $emit($type, $payload);
    }

    /** Read complete JSON arguments, including braces and escaped quotes in file content. */
    public static function toolSpans(string $response): array
    {
        $calls = [];
        $offset = 0;
        $length = strlen($response);
        while (preg_match('/TOOL_CALL:\s*(\w+)\s*(\{)/', $response, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $matches[2][1];
            $offset = $start + 1;
            $depth = 0;
            $quoted = false;
            $escaped = false;
            for ($index = $start; $index < $length; ++$index) {
                $char = $response[$index];
                if ($quoted) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($char === '\\') {
                        $escaped = true;
                    } elseif ($char === '"') {
                        $quoted = false;
                    }
                } elseif ($char === '"') {
                    $quoted = true;
                } elseif ($char === '{') {
                    ++$depth;
                } elseif ($char === '}' && --$depth === 0) {
                    $offset = $index + 1;
                    $params = json_decode(substr($response, $start, $offset - $start), true);
                    $calls[] = [
                        'tool' => $matches[1][0], 'params' => is_array($params) ? $params : null,
                        'start' => $matches[0][1], 'end' => $offset,
                    ];
                    break;
                }
            }
        }

        return $calls;
    }

    public static function parseToolCalls(string $response): array
    {
        $calls = [];
        foreach (self::toolSpans($response) as $call) {
            if ($call['params'] !== null) {
                $calls[] = ['tool' => $call['tool'], 'params' => $call['params']];
            }
        }

        return $calls;
    }

    public static function removeToolCalls(string $response): string
    {
        foreach (array_reverse(self::toolSpans($response)) as $call) {
            $response = substr_replace($response, '', $call['start'], $call['end'] - $call['start']);
        }

        return preg_replace('/TOOL_CALL:[^\r\n]*/', '', $response);
    }

    public static function toolActivity(array $toolCall, array $toolResult, int $iteration): array
    {
        return [
            'tool'      => $toolCall['tool'] ?? 'unknown',
            'params'    => self::sanitizeValue($toolCall['params'] ?? []),
            'success'   => (bool) ($toolResult['success'] ?? false),
            'error'     => $toolResult['error'] ?? null,
            'summary'   => self::summarizeResult($toolResult),
            'iteration' => $iteration,
        ];
    }

    public static function summarizeResult(array $toolResult): string
    {
        if (!($toolResult['success'] ?? false)) {
            return (string) ($toolResult['error'] ?? 'Tool failed.');
        }

        $data = $toolResult['data'] ?? null;
        if (is_array($data)) {
            if (isset($data['message'])) {
                return self::truncate((string) $data['message'], 240);
            }

            if (isset($data['success'])) {
                return ((bool) $data['success']) ? 'Tool completed successfully.' : 'Tool returned an unsuccessful result.';
            }

            return self::truncate(json_encode(self::sanitizeValue($data), JSON_UNESCAPED_SLASHES) ?: 'Tool completed.', 240);
        }

        return self::truncate((string) $data, 240);
    }

    public static function sanitizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $sanitized = [];
            foreach ($value as $key => $item) {
                $keyString = (string) $key;
                if (preg_match('/password|token|secret|key|credential/i', $keyString)) {
                    $sanitized[$key] = '[redacted]';
                    continue;
                }

                $sanitized[$key] = self::sanitizeValue($item);
            }

            return $sanitized;
        }

        if (is_string($value)) {
            return self::truncate($value, 500);
        }

        return $value;
    }

    public static function truncate(string $value, int $limit): string
    {
        if (strlen($value) <= $limit) {
            return $value;
        }

        return rtrim(substr($value, 0, $limit - 3)) . '...';
    }
}
