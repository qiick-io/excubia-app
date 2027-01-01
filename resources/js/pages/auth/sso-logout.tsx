import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { login } from '@/routes';

/** Clears local browser history before continuing sign-out at the identity provider. */
export default function SsoLogout() {
    const url = usePage().flash.oidcLogoutUrl;

    useEffect(() => {
        router.clearHistory();
        window.location.replace(typeof url === 'string' ? url : login.url());
    }, [url]);

    return null;
}
