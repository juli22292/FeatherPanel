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

/** Reads the binary NBT files of Minecraft Java (level.dat, player data) into arrays. */
final class NbtReader
{
    private const MAX_BYTES = 33554432;
    private const MAX_DEPTH = 256;

    private int $offset = 0;

    private function __construct(private readonly string $data)
    {
    }

    /** Content of the root compound. Longs are returned as int, compounds and lists as array. */
    public static function read(string $data): array
    {
        if (str_starts_with($data, "\x1f\x8b")) {
            $data = @gzdecode($data, self::MAX_BYTES);
        } elseif (str_starts_with($data, "\x78")) {
            $data = @gzuncompress($data, self::MAX_BYTES);
        }
        if (!is_string($data) || strlen($data) > self::MAX_BYTES || ($data[0] ?? '') !== "\x0a") {
            throw new \RuntimeException('This is not an NBT file');
        }
        $reader = new self($data);
        $reader->offset = 1;
        $reader->string();

        return $reader->compound(0);
    }

    private function compound(int $depth): array
    {
        $values = [];
        while (($type = $this->number('C', 1)) !== 0) {
            $name = $this->string();
            $values[$name] = $this->value($type, $depth + 1);
        }

        return $values;
    }

    private function value(int $type, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \RuntimeException('The NBT file is nested too deeply');
        }

        return match ($type) {
            1 => self::signed($this->number('C', 1), 8),
            2 => self::signed($this->number('n', 2), 16),
            3 => self::signed($this->number('N', 4), 32),
            4 => $this->number('J', 8),
            5 => $this->number('G', 4),
            6 => $this->number('E', 8),
            7 => $this->bytes($this->length()),
            8 => $this->string(),
            9 => $this->list($depth),
            10 => $this->compound($depth),
            11 => array_map(static fn (int $n): int => self::signed($n, 32), $this->numbers('N', 4)),
            12 => $this->numbers('J', 8),
            default => throw new \RuntimeException('Unknown NBT tag ' . $type),
        };
    }

    private function list(int $depth): array
    {
        $type = $this->number('C', 1);
        $length = $this->length();
        $values = [];
        for ($i = 0; $i < $length && $type !== 0; ++$i) {
            $values[] = $this->value($type, $depth + 1);
        }

        return $values;
    }

    private function numbers(string $format, int $size): array
    {
        $length = $this->length();

        return $length === 0 ? [] : array_values(unpack($format . '*', $this->bytes($length * $size)));
    }

    private function length(): int
    {
        return max(0, self::signed($this->number('N', 4), 32));
    }

    private function string(): string
    {
        return mb_scrub($this->bytes($this->number('n', 2)));
    }

    private function number(string $format, int $size): int | float
    {
        return unpack($format, $this->bytes($size))[1];
    }

    private function bytes(int $length): string
    {
        if ($this->offset + $length > strlen($this->data)) {
            throw new \RuntimeException('The NBT file ends too early');
        }
        $bytes = substr($this->data, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    private static function signed(int $value, int $bits): int
    {
        return $value >= 1 << ($bits - 1) ? $value - (1 << $bits) : $value;
    }
}
