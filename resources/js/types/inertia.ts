export interface AuthUser {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    can_access_admin: boolean;
    username: string | null;
    display_name?: string | null;
    avatar: string | null;
    verified: boolean;
    two_factor_enabled: boolean;
}

export interface FlashMessages {
    success?: string | null;
    error?: string | null;
    bridge_token?: string | null;
    plain_token?: string | null;
    webhook_secret?: string | null;
    [key: string]: unknown;
}

export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

export interface AnnouncementBanner {
    text: string;
    type: string;
    link: string;
}

export interface SharedPageProps {
    app: {
        name: string;
        logo: string | null;
        logo_dark: string | null;
        version: string;
        theme: Record<string, unknown>;
    };
    auth: {
        user: AuthUser | null;
    };
    flash: FlashMessages;
    announcementBanner: AnnouncementBanner | null;
    impersonating: { name: string } | null;
    registrationEnabled: boolean;
    cookieConsent?: boolean;
    twoFactorGraceDaysRemaining: number | null;
    [key: string]: unknown;
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: SharedPageProps;
    }
}
