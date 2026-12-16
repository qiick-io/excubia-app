/**
 * Whether a flash toast delivery should announce, given the last spent id.
 * Legacy payloads without `id` always announce (notifications.md FB1).
 */
export function shouldAnnounceFlashToast(
    deliveryId: string | undefined,
    lastDeliveryId: string,
): boolean {
    if (typeof deliveryId !== 'string' || deliveryId === '') {
        return true;
    }

    return deliveryId !== lastDeliveryId;
}
