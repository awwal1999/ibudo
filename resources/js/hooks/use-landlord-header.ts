import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';

/**
 * Sends the landlord this page was rendered for on every write, so the server can refuse a write from a stale
 * tab after another tab switched landlord or role. Must match ResolveCurrentLandlord::HEADER.
 */
export function useLandlordHeader(): void {
    const { landlord, nav } = usePage().props;
    const landlordId = landlord?.id ?? nav?.id ?? null;

    useEffect(() => {
        if (landlordId === null) {
            return;
        }

        return router.on('before', (event) => {
            const visit = event.detail.visit;

            if (visit.method !== 'get') {
                visit.headers['X-Landlord-Id'] = String(landlordId);
            }
        });
    }, [landlordId]);
}
