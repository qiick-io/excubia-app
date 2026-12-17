import { firstInertiaError } from '@/lib/first-inertia-error';

type DestructiveVisitHandlers = {
    setConfirming: (isConfirming: boolean) => void;
    setError: (message: string | null) => void;
    onSuccess: () => void;
    fallbackError: string;
};

/**
 * Inertia visit callbacks that keep ConfirmDestructiveDialog open on validation,
 * HTTP and network failures (app-ui #477 / destructive-actions.md).
 */
export function destructiveVisitOptions({
    setConfirming,
    setError,
    onSuccess,
    fallbackError,
}: DestructiveVisitHandlers) {
    return {
        preserveScroll: true,
        onFinish: () => setConfirming(false),
        onSuccess: () => {
            onSuccess();
            setError(null);
        },
        onError: (errors: Record<string, string | undefined>) => {
            setError(firstInertiaError(errors, fallbackError));
        },
        onHttpException: () => {
            setError(fallbackError);

            return false;
        },
        onNetworkError: () => {
            setError(fallbackError);

            return false;
        },
    };
}
