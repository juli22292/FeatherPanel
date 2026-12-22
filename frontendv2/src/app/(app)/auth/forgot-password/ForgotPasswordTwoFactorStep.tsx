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

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { ArrowRight, ShieldCheck } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Captcha } from '@/components/Captcha';
import { AuthAlert, AuthPage, AuthPageHeader, AuthPanel } from '@/components/auth/AuthUi';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { authApi } from '@/lib/api/auth';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { isCaptchaConfigured, obtainCaptchaResponseToken } from '@/lib/captchaGate';

/** Same code window as at sign-in, but a correct code leads to choosing a new password. */
export default function ForgotPasswordTwoFactorStep({ email, onBack }: { email: string; onBack: () => void }) {
    const router = useRouter();
    const { t } = useTranslation();
    const { settings } = useSettings();
    const [code, setCode] = useState('');
    const [captcha, setCaptcha] = useState('');
    const [captchaKey, setCaptchaKey] = useState(0);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    const showCaptcha = isCaptchaConfigured(settings);

    const fail = (message: string) => {
        setError(message);
        setCode('');
        setLoading(false);
        if (showCaptcha) {
            setCaptcha('');
            setCaptchaKey((prev) => prev + 1);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');

        let captchaToken = '';
        if (showCaptcha) {
            captchaToken = await obtainCaptchaResponseToken(settings ?? null, captcha);
            if (!captchaToken) {
                setError(t('validation.captcha_required'));
                return;
            }
        }

        setLoading(true);
        try {
            const response = await authApi.forgotPasswordTwoFactor({
                email,
                code,
                ...(captchaToken ? { turnstile_token: captchaToken } : {}),
            });
            if (response.success && response.data?.token) {
                // Stay in the loading state until the next page is shown: the code is used up.
                router.replace(`/auth/reset-password?token=${encodeURIComponent(response.data.token)}`);
                return;
            }
            fail(getApiErrorMessageFromPayload(response, t, 'common.error'));
        } catch (err: unknown) {
            fail(getApiErrorMessage(err, t, 'common.error'));
        }
    };

    return (
        <AuthPage>
            <AuthPageHeader
                icon={<ShieldCheck className='h-6 w-6' />}
                title={t('auth.forgot_password.two_factor_title')}
                subtitle={t('auth.forgot_password.two_factor_subtitle', { email })}
            />

            <AuthPanel>
                <form onSubmit={handleSubmit} className='space-y-4'>
                    <Input
                        label={t('auth.verify_2fa.code')}
                        type='text'
                        value={code}
                        onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
                        placeholder='000000'
                        required
                        autoFocus
                        maxLength={6}
                        autoComplete='one-time-code'
                        inputMode='numeric'
                        className='text-center font-mono text-2xl tracking-wide'
                    />

                    <Captcha
                        refreshKey={captchaKey}
                        onVerify={setCaptcha}
                        onError={() => setCaptcha('')}
                        onExpire={() => setCaptcha('')}
                    />

                    <Button type='submit' className='group w-full' disabled={code.length !== 6} loading={loading}>
                        {!loading && (
                            <>
                                {t('auth.forgot_password.two_factor_submit')}
                                <ArrowRight className='ml-2 h-4 w-4 transition-transform group-hover:translate-x-1' />
                            </>
                        )}
                    </Button>

                    <AuthAlert variant='error'>{error}</AuthAlert>
                </form>
            </AuthPanel>

            <p className='text-muted-foreground text-center text-sm'>
                {t('auth.verify_2fa.lost_access')}{' '}
                <button
                    type='button'
                    className='text-primary hover:text-primary/80 font-semibold underline-offset-4 transition-colors hover:underline'
                    onClick={onBack}
                >
                    {t('auth.forgot_password.use_email')}
                </button>
            </p>
        </AuthPage>
    );
}
