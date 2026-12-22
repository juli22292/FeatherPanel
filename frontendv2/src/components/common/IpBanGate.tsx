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

import { useSyncExternalStore } from 'react';
import { ShieldBan } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { getIpBan, subscribeIpBan } from '@/lib/ip-ban';
import { parseApiDate } from '@/lib/dateUtils';

/** Covers the panel once the backend has refused this visitor's IP address. */
export default function IpBanGate() {
    const { t } = useTranslation();
    const ban = useSyncExternalStore(subscribeIpBan, getIpBan, () => null);

    if (!ban) return null;
    const until = parseApiDate(ban.expiresAt);

    return (
        <div
            className='bg-background fixed inset-0 z-[9999] flex items-center justify-center p-4'
            role='alertdialog'
            aria-modal='true'
            aria-labelledby='ip-ban-title'
            data-testid='ip-ban-gate'
        >
            <div className='bg-card text-card-foreground w-full max-w-md rounded-xl border p-6'>
                <ShieldBan className='text-destructive h-7 w-7' aria-hidden />
                <h1 id='ip-ban-title' className='mt-4 text-xl font-semibold'>
                    {t('ipBan.title')}
                </h1>
                <p className='text-muted-foreground mt-2 text-sm'>{t('ipBan.description')}</p>
                <dl className='mt-5 space-y-3 text-sm'>
                    {ban.reason && (
                        <div>
                            <dt className='text-muted-foreground'>{t('ipBan.reason')}</dt>
                            <dd className='break-words'>{ban.reason}</dd>
                        </div>
                    )}
                    <div>
                        <dt className='text-muted-foreground'>{t('ipBan.until')}</dt>
                        <dd>
                            {until
                                ? until.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
                                : t('ipBan.permanent')}
                        </dd>
                    </div>
                </dl>
                <Button variant='outline' className='mt-6' onClick={() => window.location.reload()}>
                    {t('ipBan.retry')}
                </Button>
            </div>
        </div>
    );
}
