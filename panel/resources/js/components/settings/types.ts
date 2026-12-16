import type { Sso } from '@/components/workspace/sso';
import type { Passkey } from '@/types/auth';

export type ConnectedAccount = {
    provider: string;
    label: string;
    connected: boolean;
    email: string | null;
    connectedAt: string | null;
    canDisconnect: boolean;
};

export type DeleteAccountProps = {
    hasPassword: boolean;
    email: string;
    goes: string[];
    blocking: string[];
    support: string;
};

export type EmailDomain = {
    id: number;
    domain: string;
    verified: boolean;
    verifiedAt: string | null;
    checkedAt: string | null;
    record: { name: string; value: string };
};

export type EmailDomains = {
    available: boolean;
    domains: EmailDomain[];
};

export type GoogleSignIn = {
    available: boolean;
    verifiedDomains: string[];
    join: 'off' | 'auto' | 'request';
    joinRole: string;
    requireGoogle: boolean;
    isOwner: boolean;
    signedInWithDomain: string | null;
    hasStaffRoles: boolean;
    hasCustomRoles: boolean;
    customRoles: { id: number; name: string }[];
};

export type NotificationPreferences = {
    alertEmails: 'all' | 'problems' | 'none';
    weeklySummary: boolean;
    getsAlerts: boolean;
};

export type ProfileSettingsProps = {
    workspace?: { slug: string; name: string } | null;
    mustVerifyEmail?: boolean;
    hasPassword?: boolean;
    status?: string | null;
    notifications?: NotificationPreferences | null;
    deleteAccount: DeleteAccountProps;
};

export type SecurityEvent = {
    id: number;
    text: string;
    by: string | null;
    device: string | null;
    ip: string | null;
    tone: 'good' | 'warn' | 'bad' | 'neutral';
    createdAt: string;
};

export type SecuritySettingsProps = {
    passwordRules: string;
    hasPassword: boolean;
    connectedAccounts: ConnectedAccount[];
    devices: SignedInDevice[] | null;
    securityEvents: SecurityEvent[];
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

export type SignedInDevice = {
    key: string;
    device: string | null;
    ip: string | null;
    lastActiveAt: string;
    current: boolean;
};

export type WorkspaceSecurityProps = {
    workspace: {
        slug: string;
        name: string;
        [key: string]: unknown;
    };
    canManageSettings: boolean;
    requireTwoFactor: boolean;
    withoutTwoFactor: { id: number; name: string; email: string }[];
    emailDomains: EmailDomains | null;
    googleSignIn: GoogleSignIn | null;
    sso?: Sso | null;
};
