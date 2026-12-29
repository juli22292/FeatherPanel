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

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import axios from 'axios';
import { AlertTriangle } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useSession } from '@/contexts/SessionContext';
import { useTranslation } from '@/contexts/TranslationContext';
import Permissions from '@/lib/permissions';
import { cn } from '@/lib/utils';
import type { LicenseStatus, OfficialNotice } from '@/types/license';

/** Shows root administrators that the provider suggests moving to the official FeatherPanel. */
export function OfficialNoticeBanner({ className }: { className?: string }) {
    const { hasPermission } = useSession();
    const { t } = useTranslation();
    const pathname = usePathname();
    const [notice, setNotice] = useState<OfficialNotice | null>(null);
    const isAdmin = hasPermission(Permissions.ADMIN_ROOT);

    useEffect(() => {
        if (!isAdmin) return;
        const controller = new AbortController();
        axios
            .get<{ data: LicenseStatus }>('/api/admin/license', { signal: controller.signal })
            .then(({ data }) => setNotice(data.data.notice))
            .catch(() => undefined);
        return () => controller.abort();
    }, [isAdmin]);

    if (!isAdmin || !notice || pathname === '/admin/license') return null;

    return (
        <div
            className={cn('fp-surface shrink-0 rounded-lg border p-4', className)}
            role='status'
            data-testid='official-notice'
        >
            <div className='flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4'>
                <div className='flex min-w-0 flex-1 items-start gap-3'>
                    <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-500' />
                    <div className='min-w-0'>
                        <h3 className='text-sm font-semibold'>{t('license.official.bannerTitle')}</h3>
                        <p className='text-muted-foreground mt-0.5 line-clamp-3 text-sm break-words'>{notice.reason}</p>
                    </div>
                </div>
                <Button asChild size='sm'>
                    <Link href='/admin/license#official'>{t('license.official.bannerAction')}</Link>
                </Button>
            </div>
        </div>
    );
}
