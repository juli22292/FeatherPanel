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

import type { ReactNode } from 'react';
import { useRouter } from 'next/navigation';
import { ShieldAlert, type LucideIcon } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { PageLoading } from '@/components/featherui/PageLoading';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { safeBack } from '@/lib/safe-back';
import type { MinecraftTool } from '@/lib/minecraftTools';

interface MinecraftToolGateProps {
    uuidShort: string;
    tool: MinecraftTool;
    icon: LucideIcon;
    children: ReactNode;
}

/** Shows a built-in Minecraft tool only on servers it is turned on for, to users who may read files. */
export function MinecraftToolGate({ uuidShort, tool, icon, children }: MinecraftToolGateProps) {
    const { t } = useTranslation();
    const router = useRouter();
    const { hasPermission, server } = useServerPermissions(uuidShort);

    // A refresh of the server details keeps the page, so open tabs and dialogs stay as they are.
    if (!server) return <PageLoading />;

    const canRead = hasPermission('file.read');
    if (canRead && server.minecraft_tools?.[tool]) return <>{children}</>;

    return (
        <EmptyState
            title={canRead ? t('minecraftTools.disabledTitle') : t('common.accessDenied')}
            description={canRead ? t('minecraftTools.disabledDescription') : t('minecraftTools.noAccess')}
            icon={canRead ? icon : ShieldAlert}
            action={
                <Button variant='secondary' onClick={() => safeBack(router)}>
                    {t('common.goBack')}
                </Button>
            }
        />
    );
}
