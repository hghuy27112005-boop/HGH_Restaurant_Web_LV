export function refundPaymentStatus(paymentStatus, refund) {
    if (refund?.status === 'refund_received') return 'refund_received';
    if (refund?.status === 'refunded') return 'refunded';
    if (['pending', 'processing', 'failed'].includes(refund?.status)) return 'refund_pending';
    return paymentStatus;
}
