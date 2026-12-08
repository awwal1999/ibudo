import type { Auth, LandlordContext } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            landlord: LandlordContext | null;
            nav: LandlordContext | null;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
