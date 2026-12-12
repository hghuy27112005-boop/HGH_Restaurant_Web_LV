import React, { useCallback, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { deliveryAPI } from '../../services/api';
import { EmptyState, Loading } from '../../components/Shared';
import i18n from '../../i18n';
import { translateDishName } from '../../dishTranslations';
import { useAuthContext } from '../../context/AuthContext';

const formatDate = value => value ? new Date(value).toLocaleString(i18n.language === 'en' ? 'en-US' : 'vi-VN', { dateStyle: 'short', timeStyle: 'short' }) : '—';

export default function CourierDeliveriesPage() {
    const { user, logout } = useAuthContext();
    const [board, setBoard] = useState({ active: null, queue: [] });
    const [activeModal, setActiveModal] = useState(null);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const refresh = useCallback(async () => {
        const response = await deliveryAPI.getCourierBoard();
        setBoard({ active: response.data?.active || null, queue: response.data?.queue || [] });
    }, []);
    useEffect(() => {
        refresh().catch(() => setError(i18n.t('orders.courierLoadFailed'))).finally(() => setLoading(false));
        const timer = window.setInterval(() => refresh().catch(() => {}), 10000);
        return () => window.clearInterval(timer);
    }, [refresh]);

    const act = async (delivery, action) => {
        setBusy(true); setError('');
        try {
            if (action === 'claim') {
                await deliveryAPI.claim(delivery.delivery_id);
                setActiveModal('active');
            } else await deliveryAPI.arrived(delivery.delivery_id);
            await refresh();
        } catch (e) {
            setError(e.response?.data?.message || i18n.t('orders.courierActionFailed'));
            await refresh().catch(() => {});
        } finally { setBusy(false); }
    };

    if (loading) return <Loading />;
    const modalTitle = activeModal === 'active' ? i18n.t('orders.courierActive') : i18n.t('orders.courierQueue');
    const renderCard = (delivery, active = false) => {
        const bill = delivery.order?.bill?.bill_id || delivery.order_id;
        const items = delivery.order?.items || [];
        return <article key={delivery.delivery_id} className="overflow-hidden rounded-xl border border-amber-300 bg-amber-50 shadow-sm dark:border-amber-700 dark:bg-amber-950/40">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-amber-200 px-4 py-3 dark:border-amber-800">
                <h2 className="min-w-0 break-words font-bold text-gray-900 dark:text-white">{i18n.t('orders.order')} {bill} <span className="font-normal">· {delivery.order?.user?.username || '—'}</span></h2>
                {active && <span className="rounded-full bg-blue-100 px-3 py-1 text-sm font-semibold text-blue-900 dark:bg-blue-900 dark:text-blue-100">{i18n.t('orders.courierActive')}</span>}
            </div>
            <div className="grid gap-3 p-4 sm:grid-cols-2">
                <section className="sm:col-span-2"><h3 className="mb-1 text-xs font-bold uppercase tracking-wide text-gray-500">{i18n.t('orders.items')}</h3><ul className="flex flex-wrap gap-2">{items.map(item => <li key={item.order_item_id || item.dish_id} className="rounded-lg bg-white px-3 py-2 text-sm font-medium text-gray-900 shadow-sm dark:bg-gray-800 dark:text-white">{translateDishName(item.dish, i18n.language)} × {item.quantity}</li>)}</ul></section>
                <section className="sm:col-span-2 min-w-0"><h3 className="mb-1 text-xs font-bold uppercase tracking-wide text-gray-500">{i18n.t('orders.deliveryAddress')}</h3><p className="break-words text-gray-900 dark:text-gray-100">{delivery.address}</p></section>
                <section><h3 className="mb-1 text-xs font-bold uppercase tracking-wide text-gray-500">{i18n.t('orders.estimatedDispatch')}</h3><p className="font-semibold text-gray-900 dark:text-gray-100">{formatDate(delivery.ship_at)}</p></section>
                <section><h3 className="mb-1 text-xs font-bold uppercase tracking-wide text-gray-500">{i18n.t('orders.estimatedArrival')}</h3><p className="font-semibold text-gray-900 dark:text-gray-100">{formatDate(delivery.estimated_completion_at)}</p></section>
            </div>
            {active && delivery.delivery_status === 'shipping' && <div className="px-4 pb-4"><button type="button" disabled={busy || !!delivery.courier_arrived_at} onClick={() => act(delivery, 'arrived')} className="min-h-11 w-full rounded-lg bg-indigo-700 px-4 py-2 font-bold text-white hover:bg-indigo-800 disabled:cursor-not-allowed disabled:opacity-50">{delivery.courier_arrived_at ? i18n.t('orders.courierArrivalSent') : i18n.t('orders.courierArrival')}</button></div>}
            {!active && <div className="px-4 pb-4"><button type="button" disabled={busy} onClick={() => act(delivery, 'claim')} className="min-h-11 w-full rounded-lg bg-emerald-700 px-4 py-2 font-bold text-white hover:bg-emerald-800 disabled:opacity-50">{i18n.t('orders.claimDelivery')}</button></div>}
        </article>;
    };

    return <div className="min-h-screen bg-gradient-to-br from-slate-100 to-amber-50 px-4 py-5 text-slate-900 dark:from-slate-950 dark:to-slate-900 dark:text-slate-100 sm:px-8 sm:py-8">
        <div className="mx-auto max-w-5xl">
            <header className="mb-8 flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white/90 p-4 shadow-sm dark:border-slate-800 dark:bg-slate-900/90 sm:p-6">
                <div className="flex items-center gap-3"><img src="/hgh-apple.png" alt="HGH" className="h-12 w-12 object-contain" /><div><p className="text-xs font-bold uppercase tracking-widest text-red-600 dark:text-red-300">HGH Restaurant</p><h1 className="text-2xl font-black">{i18n.t('orders.courierPortalTitle')}</h1><p className="text-sm text-slate-500 dark:text-slate-400">{user?.username}</p></div></div>
                <button type="button" onClick={logout} className="min-h-11 rounded-lg border border-slate-300 px-4 font-semibold hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-800">{i18n.t('common.logout')}</button>
            </header>

            {error && <p role="alert" className="mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">{error}</p>}
            <div className="grid gap-4 sm:grid-cols-2">
                <button type="button" onClick={() => setActiveModal('queue')} className="min-h-36 rounded-2xl border border-amber-300 bg-amber-100 p-6 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:border-amber-800 dark:bg-amber-950/60">
                    <span className="flex items-center justify-between gap-3"><span><i className="fas fa-inbox mr-2 text-amber-700 dark:text-amber-300" aria-hidden="true" /><span className="text-xl font-black">{i18n.t('orders.courierQueue')}</span></span><span className="rounded-full bg-amber-700 px-3 py-1 text-sm font-bold text-white">{board.queue.length}</span></span>
                    <span className="mt-3 block text-sm text-slate-700 dark:text-slate-300">{i18n.t('orders.courierQueueDescription')}</span>
                </button>
                <button type="button" onClick={() => board.active && setActiveModal('active')} disabled={!board.active} className="min-h-36 rounded-2xl border border-blue-300 bg-blue-50 p-6 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md disabled:cursor-default dark:border-blue-900 dark:bg-blue-950/30">
                    <span className="flex items-center justify-between gap-3"><span><i className="fas fa-truck-fast mr-2 text-blue-700 dark:text-blue-300" aria-hidden="true" /><span className="text-xl font-black">{i18n.t('orders.courierActive')}</span></span><span className="rounded-full bg-blue-700 px-3 py-1 text-sm font-bold text-white">{board.active ? 1 : 0}</span></span>
                    <span className="mt-3 block text-sm text-slate-700 dark:text-slate-300">{i18n.t('orders.courierActiveDescription')}</span>
                </button>
            </div>
            {board.queue.length === 0 && !board.active && <div className="mt-5"><EmptyState icon="🏍️" title={i18n.t('orders.courierDeliveries')} description={i18n.t('orders.courierEmpty')} /></div>}
        </div>

        {activeModal && createPortal(
            <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-2 sm:p-6" onMouseDown={event => { if (event.target === event.currentTarget) setActiveModal(null); }}>
                <section role="dialog" aria-modal="true" aria-label={modalTitle} className="flex max-h-[95vh] w-full max-w-6xl flex-col overflow-hidden rounded-2xl border border-slate-300 bg-slate-50 shadow-2xl dark:border-slate-700 dark:bg-slate-950">
                    <header className="flex items-center justify-between gap-3 bg-red-600 px-4 py-4 text-white sm:px-6"><div><p className="text-xs font-bold uppercase tracking-widest text-red-100">{i18n.t('orders.courierPortalTitle')}</p><h2 className="text-xl font-black">{modalTitle}</h2></div><button type="button" onClick={() => setActiveModal(null)} aria-label={i18n.t('common.close')} className="min-h-10 min-w-10 rounded-lg text-2xl hover:bg-white/15">×</button></header>
                    <div className="flex-1 overflow-y-auto p-3 sm:p-5">
                        {activeModal === 'active' && board.active
                            ? <div className="space-y-4">{renderCard(board.active, true)}{board.active.delivery_status === 'awaiting_customer' && <p className="rounded-lg bg-blue-50 p-3 text-blue-900 dark:bg-blue-950 dark:text-blue-100">{i18n.t('orders.courierAwaitCustomer')}</p>}</div>
                            : board.queue.length ? <div className="grid gap-3 xl:grid-cols-2">{board.queue.map(row => renderCard(row))}</div>
                                : <p className="rounded-xl bg-white p-8 text-center text-slate-500 dark:bg-slate-900 dark:text-slate-300">{i18n.t('orders.courierEmpty')}</p>}
                    </div>
                </section>
            </div>, document.body
        )}
    </div>;
}
