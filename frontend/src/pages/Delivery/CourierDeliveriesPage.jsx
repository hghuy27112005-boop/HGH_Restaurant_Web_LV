import React, { useCallback, useEffect, useState } from 'react';
import { deliveryAPI, adminAPI } from '../../services/api';
import { Badge, EmptyState, Loading, Modal } from '../../components/Shared';
import i18n from '../../i18n';

const CourierDeliveriesPage = () => {
    const [deliveries, setDeliveries] = useState([]);
    const [loading, setLoading] = useState(true);
    const [busyId, setBusyId] = useState(null);
    const [codes, setCodes] = useState({});
    const [result, setResult] = useState(null);

    const refresh = useCallback(async () => {
        const response = await deliveryAPI.getAssigned();
        setDeliveries(response.data?.data || []);
    }, []);

    useEffect(() => {
        refresh().catch(() => setResult({ ok: false, message: i18n.t('orders.courierLoadFailed') }))
            .finally(() => setLoading(false));
    }, [refresh]);

    const act = async (delivery, action, extra = {}) => {
        if (busyId) return;
        setBusyId(delivery.delivery_id);
        try {
            const response = await adminAPI.deliveries.workflow(delivery.delivery_id, action, extra);
            await refresh();
            if (action === 'courier_arrived') {
                setResult({ ok: true, message: i18n.t('orders.courierArrived') });
            } else if (action === 'verify_receipt_code') {
                setResult({ ok: true, message: i18n.t('orders.receiptVerified') });
                setCodes(current => ({ ...current, [delivery.delivery_id]: '' }));
            }
        } catch (error) {
            if (action === 'verify_receipt_code') await refresh().catch(() => {});
            setResult({
                ok: false,
                message: error.response?.data?.verification?.locked
                    ? i18n.t('orders.receiptLocked')
                    : error.response?.data?.message || i18n.t('orders.receiptIncorrect'),
            });
            setCodes(current => ({ ...current, [delivery.delivery_id]: '' }));
        } finally {
            setBusyId(null);
        }
    };

    if (loading) return <Loading />;

    return (
        <main className="mx-auto min-h-[70vh] w-full max-w-5xl px-3 py-5 text-gray-900 dark:text-gray-100 sm:px-5 sm:py-8">
            <h1 className="mb-5 text-2xl font-bold">{i18n.t('orders.courierDeliveries')}</h1>
            {deliveries.length === 0 ? (
                <EmptyState icon="🏍️" title={i18n.t('orders.courierDeliveries')} description={i18n.t('orders.courierEmpty')} />
            ) : (
                <div className="space-y-4">
                    {deliveries.map(delivery => {
                        const status = delivery.delivery_status;
                        const billId = delivery.order?.bill?.bill_id || delivery.order_id;
                        const code = codes[delivery.delivery_id] || '';
                        return (
                            <article key={delivery.delivery_id} className="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900 sm:p-5">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <h2 className="break-words text-lg font-semibold">{i18n.t('orders.order')} {billId}</h2>
                                        <p className="mt-1 break-words text-sm text-gray-600 dark:text-gray-300">{delivery.address}</p>
                                        <p className="mt-1 text-sm text-gray-600 dark:text-gray-300">{delivery.order?.user?.username || ''}</p>
                                    </div>
                                    <Badge variant={['awaiting_receipt_otp', 'awaiting_customer'].includes(status) ? 'warning' : status === 'completed' ? 'success' : 'info'}>
                                        {i18n.t(`orders.status.delivery.${status}`, { defaultValue: status })}
                                    </Badge>
                                </div>

                                {status === 'shipping' && !delivery.courier_arrived_at && (
                                    <button type="button" disabled={busyId !== null} onClick={() => act(delivery, 'courier_arrived')} className="mt-4 min-h-11 rounded-lg bg-indigo-700 px-4 py-2 font-semibold text-white hover:bg-indigo-800 disabled:opacity-50">
                                        {i18n.t('orders.courierArrival')}
                                    </button>
                                )}
                                {status === 'awaiting_receipt_otp' && !delivery.receipt_verified_at && (
                                    <div className="mt-4 flex flex-col gap-2 sm:flex-row">
                                        <input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={event => setCodes(current => ({ ...current, [delivery.delivery_id]: event.target.value.replace(/\D/g, '').slice(0, 6) }))} placeholder={i18n.t('orders.receiptCode')} aria-label={i18n.t('orders.receiptCode')} className="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-white" />
                                        <button type="button" disabled={busyId !== null || code.length !== 6} onClick={() => act(delivery, 'verify_receipt_code', { receipt_code: code })} className="min-h-11 rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 disabled:opacity-50">
                                            {i18n.t('orders.verifyReceipt')}
                                        </button>
                                    </div>
                                )}
                                {status === 'awaiting_customer' && <p className="mt-4 text-sm text-green-800 dark:text-green-200">{i18n.t('orders.status.delivery.awaiting_customer')}</p>}
                            </article>
                        );
                    })}
                </div>
            )}

            <Modal isOpen={!!result} title={i18n.t('orders.receiptResult')} showHeaderClose showFooterClose={false} onClose={() => setResult(null)}>
                <p role={result?.ok ? 'status' : 'alert'} className={result?.ok ? 'text-green-800 dark:text-green-200' : 'text-red-800 dark:text-red-200'}>{result?.message}</p>
            </Modal>
        </main>
    );
};

export default CourierDeliveriesPage;
