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

import { Copy } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { copyToClipboard } from '@/lib/utils';

/** The installation ID that activation keys are issued for, with a copy button. */
export default function InstallationId({ id }: { id: string }) {
    const { t } = useTranslation();

    return (
        <div className='space-y-2'>
            <span className='text-sm font-medium'>{t('license.installationId')}</span>
            <div className='flex items-center gap-2'>
                <code
                    className='bg-muted/30 border-border/50 flex-1 rounded-xl border px-4 py-3 font-mono text-sm font-semibold tracking-wide select-all'
                    data-testid='license-installation-id'
                >
                    {id}
                </code>
                <Button
                    type='button'
                    variant='outline'
                    size='icon'
                    aria-label={t('license.copyId')}
                    title={t('license.copyId')}
                    onClick={() => void copyToClipboard(id, t)}
                >
                    <Copy className='h-4 w-4' />
                </Button>
            </div>
            <p className='text-muted-foreground text-xs'>{t('license.installationHint')}</p>
        </div>
    );
}
