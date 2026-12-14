import React, { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../services/api';

export default function RejectionResultPage() {
    const { t } = useTranslation();
    const [params] = useSearchParams();
    const [result, setResult] = useState(null);
    const [loading, setLoading] = useState(true);
    const id = params.get('refund_id');
    useEffect(() => {
        let active = true;
        setLoading(true);
        if (!id) { setLoading(false); return () => { active = false; }; }
        adminAPI.refunds.rejectionResult(id).then(response => { if (active) setResult(response.data); })
            .catch(() => { if (active) setResult(null); })
            .finally(() => { if (active) setLoading(false); });
        return () => { active = false; };
    }, [id]);
    const success = ['refunded', 'refund_received'].includes(result?.status);
    return <main className="mx-auto my-8 w-full max-w-2xl px-4">
        <section className="rounded-xl border border-gray-200 bg-white p-6 text-center shadow-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
            {loading ? <p role="status">{t('refunds.loading')}</p> : <>
                <div className={`mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full border-4 text-3xl font-bold ${success ? 'border-green-600 text-green-600' : 'border-red-600 text-red-600'}`} aria-hidden="true">{success ? '✓' : '✕'}</div>
                <h1 className="text-xl font-bold">{t(success ? 'orders.rejectionCompleteTitle' : 'orders.rejectionCheckoutIncomplete')}</h1>
                <p className="mt-4 break-words">{success ? t('orders.rejectionComplete', { type: t(result.order_type === 'delivery' ? 'orders.rejectionDelivery' : 'orders.rejectionBooking'), bill: result.bill_id, username: result.username }) : t('orders.rejectionCheckoutRetry')}</p>
                <Link to={result?.order_type === 'booking_table' ? '/admin/orders/bookings' : '/admin/orders/deliveries'} className="mt-6 inline-flex min-h-11 items-center rounded-lg bg-red-600 px-4 font-semibold text-white hover:bg-red-700">{t('orders.rejectionBackToOrders')}</Link>
            </>}
        </section>
    </main>;
}
