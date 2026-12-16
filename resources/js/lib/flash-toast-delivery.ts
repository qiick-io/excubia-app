/**
 * Flash toast delivery helpers (notifications.md FB1 / ADR 0021).
 *
 * Consumed delivery ids live for the lifetime of the JS module so remounts and
 * interleaved replays of a spent id stay silent, while new ids with identical
 * text still announce. Legacy payloads without `id` always announce.
 */

/** Module-scoped so FlashToasts remounts keep the spent set. */
export const consumedFlashDeliveryIds = new Set<string>();

/**
 * Whether a flash toast delivery should announce.
 */
export function shouldAnnounceFlashToast(
    deliveryId: string | undefined,
    consumedDeliveryIds: Set<string> = consumedFlashDeliveryIds,
): boolean {
    if (typeof deliveryId !== 'string' || deliveryId === '') {
        return true;
    }

    return !consumedDeliveryIds.has(deliveryId);
}

/**
 * Marks a delivery id as spent after it has been announced.
 */
export function rememberFlashDeliveryId(
    deliveryId: string | undefined,
    consumedDeliveryIds: Set<string> = consumedFlashDeliveryIds,
): void {
    if (typeof deliveryId === 'string' && deliveryId !== '') {
        consumedDeliveryIds.add(deliveryId);
    }
}
