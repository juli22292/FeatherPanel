/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

'use client';

import { useParams } from 'next/navigation';
import { Users } from 'lucide-react';
import { PlayerManager } from '@/components/server/minecraft/PlayerManager';
import { MinecraftToolGate } from '@/components/server/MinecraftToolGate';

export default function MinecraftPlayersPage() {
    const { uuidShort } = useParams<{ uuidShort: string }>();

    return (
        <MinecraftToolGate uuidShort={uuidShort} tool='players' icon={Users}>
            <PlayerManager uuidShort={uuidShort} />
        </MinecraftToolGate>
    );
}
