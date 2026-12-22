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

import * as React from 'react';
import Link from 'next/link';
import { Loader2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/TranslationContext';

/** Calls `reload` again and again while an installation runs. */
export function useInstallPolling(running: boolean, reload: () => Promise<void> | void) {
    React.useEffect(() => {
        if (!running) return;
        const timer = setInterval(() => void reload(), 5000);
        return () => clearInterval(timer);
    }, [running, reload]);
}

/** The installation the node is working on right now. */
export function InstallProgress({ uuidShort, name }: { uuidShort: string; name: string }) {
    const { t } = useTranslation();

    return (
        <div
            role='status'
            className='fp-surface-solid flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center'
        >
            <Loader2 className='text-primary h-5 w-5 shrink-0 animate-spin' aria-hidden />
            <div className='min-w-0 flex-1'>
                <p className='truncate text-sm font-semibold'>{t('minecraftTools.install.running', { name })}</p>
                <p className='text-muted-foreground text-xs'>{t('minecraftTools.install.runningHint')}</p>
            </div>
            <Button asChild size='sm' variant='outline'>
                <Link href={`/server/${uuidShort}`}>{t('minecraftTools.install.openConsole')}</Link>
            </Button>
        </div>
    );
}

const STATUS_STYLE: Record<string, string> = {
    installed: 'bg-emerald-500/10 text-emerald-600',
    failed: 'bg-red-500/10 text-red-600',
    pending: 'bg-blue-500/10 text-blue-600',
    installing: 'bg-blue-500/10 text-blue-600',
    finished: 'bg-blue-500/10 text-blue-600',
};

export function InstallStatus({ status }: { status: string }) {
    const { t } = useTranslation();
    const labels: Record<string, string> = {
        installed: t('minecraftTools.install.installed'),
        failed: t('minecraftTools.install.failed'),
        replaced: t('minecraftTools.install.replaced'),
        removed: t('minecraftTools.install.removed'),
    };

    return <Badge className={STATUS_STYLE[status]}>{labels[status] ?? t('minecraftTools.install.active')}</Badge>;
}
