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

export type LicenseReason = 'missing' | 'invalid' | 'other_installation' | 'expired' | 'revoked';

/** GET /api/admin/license: status of the stored activation key (never the key itself). */
export interface LicenseStatus {
    valid: boolean;
    type: 'none' | 'legacy' | 'signed';
    reason: LicenseReason | null;
    key_id: string | null;
    label: string | null;
    issued_at: number | null;
    expires_at: number | null;
    installation_id: string;
    signed_keys_available: boolean;
}

/** A key issued from this panel (the key itself is never stored). */
export interface IssuedLicenseKey {
    kid: string;
    installation_id: string;
    label: string | null;
    issued_at: number;
    expires_at: number | null;
    revoked_at: number | null;
}

/** GET /api/admin/license/issuer: issuing in the provider's own panel. */
export interface LicenseIssuerStatus {
    enabled: boolean;
    public_key_configured: boolean;
    github_configured: boolean;
    issued: IssuedLicenseKey[];
}
