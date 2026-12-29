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

import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { KeyRound, ShieldAlert, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageLoading } from '@/components/featherui/PageLoading';
import InstallationId from '@/components/common/InstallationId';
import LicenseIssuer from '@/components/admin/LicenseIssuer';
import OfficialSwitch from '@/components/admin/OfficialSwitch';
import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateInTz } from '@/lib/dateUtils';
import type { LicenseReason, LicenseStatus } from '@/types/license';

const endpoint = '/api/admin/license';

const reasonKeys: Record<LicenseReason, string> = {
    missing: 'license.reasons.missing',
    invalid: 'license.reasons.invalid',
    other_installation: 'license.reasons.other_installation',
    expired: 'license.reasons.expired',
    revoked: 'license.reasons.revoked',
};

export default function LicensePage() {
    const { t } = useTranslation();
    const { refetch } = useSettings();
    const [status, setStatus] = useState<LicenseStatus | null>();
    const [key, setKey] = useState('');
    const [error, setError] = useState<string>();
    const [saving, setSaving] = useState(false);

    const load = useCallback(async (signal?: AbortSignal) => {
        try {
            const { data } = await axios.get<{ data: LicenseStatus }>(endpoint, { signal });
            setStatus(data.data);
        } catch (err) {
            if (!axios.isCancel(err)) setStatus(null);
        }
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal);
        return () => controller.abort();
    }, [load]);

    async function save() {
        const trimmed = key.trim();
        if (!trimmed || saving) return;
        setSaving(true);
        setError(undefined);
        try {
            const { data } = await axios.post<{ data: LicenseStatus }>(endpoint, { key: trimmed });
            setStatus(data.data);
            setKey('');
            await refetch();
            toast.success(t('license.saved'));
        } catch (err) {
            setError(getApiErrorMessage(err, t, 'license.activationFailed'));
        } finally {
            setSaving(false);
        }
    }

    const date = (value: number | null) => (value ? formatDateInTz(new Date(value * 1000)) : null);

    return (
        <div className='space-y-5'>
            <PageHeader title={t('license.pageTitle')} description={t('license.pageDescription')} icon={KeyRound} />
            {status === undefined ? (
                <PageLoading />
            ) : status === null ? (
                <p role='alert' className='text-destructive'>
                    {t('license.loadFailed')}
                </p>
            ) : (
                <>
                    <PageCard
                        title={t('license.statusTitle')}
                        icon={status.valid ? ShieldCheck : ShieldAlert}
                        variant={!status.valid ? 'danger' : status.type === 'legacy' ? 'warning' : 'default'}
                    >
                        <div className='space-y-5'>
                            <div className='space-y-1'>
                                <p className='font-semibold' data-testid='license-status'>
                                    {status.valid ? t('license.statusActive') : t('license.statusInactive')}
                                    {status.valid && (
                                        <span className='text-muted-foreground font-normal'>
                                            {' · '}
                                            {status.type === 'legacy'
                                                ? t('license.typeLegacy')
                                                : t('license.typeSigned')}
                                        </span>
                                    )}
                                </p>
                                {!status.valid && status.reason && (
                                    <p className='text-muted-foreground text-sm'>{t(reasonKeys[status.reason])}</p>
                                )}
                                {status.valid && status.type === 'legacy' && (
                                    <p className='text-sm text-orange-500'>{t('license.legacyWarning')}</p>
                                )}
                            </div>

                            <InstallationId id={status.installation_id} />

                            {status.type === 'signed' && (
                                <dl className='grid gap-4 text-sm sm:grid-cols-2'>
                                    <Detail label={t('license.keyId')} value={status.key_id} mono />
                                    <Detail label={t('license.issuedTo')} value={status.label} />
                                    <Detail label={t('license.issuedAt')} value={date(status.issued_at)} />
                                    <Detail
                                        label={t('license.validUntil')}
                                        value={date(status.expires_at) ?? t('license.noExpiry')}
                                    />
                                </dl>
                            )}
                        </div>
                    </PageCard>

                    <PageCard title={t('license.replaceTitle')} description={t('license.replaceDescription')}>
                        <form
                            className='space-y-4'
                            onSubmit={(event) => {
                                event.preventDefault();
                                void save();
                            }}
                        >
                            <Input
                                value={key}
                                onChange={(event) => setKey(event.target.value)}
                                placeholder={t('license.keyPlaceholder')}
                                autoComplete='off'
                                spellCheck={false}
                                className='font-mono'
                                error={error}
                                data-testid='license-page-key-input'
                            />
                            <Button type='submit' loading={saving} disabled={saving || key.trim().length === 0}>
                                {t('license.save')}
                            </Button>
                        </form>
                    </PageCard>

                    <LicenseIssuer />

                    <OfficialSwitch />
                </>
            )}
        </div>
    );
}

function Detail({ label, value, mono }: { label: string; value: string | null; mono?: boolean }) {
    if (!value) return null;
    return (
        <div className='space-y-1'>
            <dt className='text-muted-foreground'>{label}</dt>
            <dd className={mono ? 'font-mono font-semibold' : 'font-semibold'}>{value}</dd>
        </div>
    );
}
