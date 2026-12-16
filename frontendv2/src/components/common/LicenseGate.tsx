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

import * as React from 'react';
import axios, { AxiosError } from 'axios';
import { KeyRound, Loader2, ShieldAlert } from 'lucide-react';
import { useSettings } from '@/contexts/SettingsContext';
import { useSession } from '@/contexts/SessionContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import Permissions from '@/lib/permissions';

/**
 * Blocks the whole panel until the fork is activated with a valid key.
 *
 * An administrator (admin.root) gets a key field; everyone else is only told the
 * panel is waiting for activation. The gate stays mounted over the app, so the
 * underlying pages cannot be reached while the panel is locked.
 */
export default function LicenseGate() {
    const { core } = useSettings();
    const { user, hasPermission, isLoading } = useSession();
    const { t } = useTranslation();

    const [key, setKey] = React.useState('');
    const [submitting, setSubmitting] = React.useState(false);
    const [error, setError] = React.useState<string | null>(null);

    // Older backends do not report license_valid; treat them as activated so the
    // gate never blocks a panel that has no activation concept at all.
    const licensed = core?.license_valid !== false;

    // Wait for the session to settle, and let logged-out visitors reach the login
    // screen. The gate only matters once someone is actually in the panel.
    if (licensed || isLoading || !user) {
        return null;
    }

    const isAdmin = hasPermission(Permissions.ADMIN_ROOT);

    const activate = async () => {
        const trimmed = key.trim();
        if (trimmed.length === 0 || submitting) return;
        setSubmitting(true);
        setError(null);
        try {
            const { data } = await axios.post('/api/admin/license', { key: trimmed });
            if (data?.success) {
                // Reload so every provider re-reads the now-valid license state.
                window.location.reload();
                return;
            }
            setError(t('license.invalidKey'));
        } catch (err) {
            const status = (err as AxiosError)?.response?.status;
            setError(status === 422 ? t('license.invalidKey') : t('license.activationFailed'));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div
            className='bg-background/95 fixed inset-0 z-[9999] flex items-center justify-center p-4 backdrop-blur-sm'
            role='dialog'
            aria-modal='true'
            data-testid='license-gate'
        >
            <div className='bg-card text-card-foreground w-full max-w-md rounded-2xl border p-6 shadow-2xl'>
                <div className='bg-primary/10 text-primary mb-4 flex h-12 w-12 items-center justify-center rounded-xl'>
                    {isAdmin ? <KeyRound className='h-6 w-6' /> : <ShieldAlert className='h-6 w-6' />}
                </div>

                {isAdmin ? (
                    <>
                        <h2 className='text-xl font-bold'>{t('license.adminTitle')}</h2>
                        <p className='text-muted-foreground mt-2 text-sm'>{t('license.adminDescription')}</p>

                        <div className='mt-5 space-y-2'>
                            <Input
                                value={key}
                                onChange={(event) => setKey(event.target.value)}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') activate();
                                }}
                                placeholder={t('license.keyPlaceholder')}
                                autoComplete='off'
                                autoFocus
                                spellCheck={false}
                                className='font-mono'
                                data-testid='license-key-input'
                            />
                            {error && <p className='text-sm font-medium text-red-400'>{error}</p>}
                        </div>

                        <Button
                            onClick={activate}
                            disabled={submitting || key.trim().length === 0}
                            className='mt-5 w-full'
                            data-testid='license-activate'
                        >
                            {submitting ? (
                                <>
                                    <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                    {t('license.activating')}
                                </>
                            ) : (
                                t('license.activate')
                            )}
                        </Button>
                    </>
                ) : (
                    <>
                        <h2 className='text-xl font-bold'>{t('license.userTitle')}</h2>
                        <p className='text-muted-foreground mt-2 text-sm'>{t('license.userDescription')}</p>
                        <div className='text-muted-foreground mt-5 flex items-center gap-2 text-sm'>
                            <Loader2 className='h-4 w-4 animate-spin' />
                            {t('license.userWaiting')}
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}
