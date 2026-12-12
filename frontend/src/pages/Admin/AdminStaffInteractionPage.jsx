import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../services/api';
import AdminShipperDispatchSection from './Orders/AdminShipperDispatchSection';

const AdminStaffInteractionPage = () => {
    const { t, i18n } = useTranslation();
    const [orders, setOrders] = useState([]);
    const [shortages, setShortages] = useState([]);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const loadSequenceRef = useRef(0);
    const loadInFlightRef = useRef(false);
    const load = useCallback(async (force = false) => {
        if (loadInFlightRef.current && !force) return;
        loadInFlightRef.current = true;
        const requestSequence = ++loadSequenceRef.current;
        try {
            const response = await adminAPI.kitchen.getQueue();
            if (requestSequence !== loadSequenceRef.current) return;
            setOrders(response.data?.data || []);
            setShortages(response.data?.shortages || []);
            setError('');
        } catch (requestError) {
            if (requestSequence === loadSequenceRef.current) setError(requestError.response?.data?.message || t('staffInteraction.loadFailed'));
        } finally {
            if (requestSequence === loadSequenceRef.current) {
                loadInFlightRef.current = false;
                setLoading(false);
            }
        }
    }, [t]);
    useEffect(() => {
        load(true);
        const timer = window.setInterval(load, 15000);
        return () => window.clearInterval(timer);
    }, [load]);
    const dispatchAll = async () => {
        setBusy(true); setMessage('');
        try {
            const response = await adminAPI.kitchen.dispatchAll();
            setMessage(response.data?.message || t('staffInteraction.dispatched'));
            await load(true);
        } catch (requestError) {
            setError(requestError.response?.data?.message || t('staffInteraction.dispatchFailed'));
        } finally { setBusy(false); }
    };
    const formatDateTime = (value) => value ? new Date(value).toLocaleString(i18n.resolvedLanguage?.startsWith('en') ? 'en-US' : 'vi-VN') : '—';
    const ingredientName = (issue) => issue.ingredient_name || issue.ingredient_name_en || issue.ingredient_id || '—';

    return (
        <main className="mx-auto w-full max-w-7xl px-4 py-5 sm:px-6 lg:px-8">
            <header className="mb-6 flex flex-wrap items-start justify-between gap-3">
                <div><h1 className="text-2xl font-bold text-red-700 dark:text-red-300">{t('staffInteraction.title')}</h1><p className="mt-1 text-sm text-slate-600 dark:text-slate-300">{t('staffInteraction.kitchenIntro')}</p></div>
                <button type="button" onClick={() => load(true)} disabled={loading || busy} className="min-h-11 rounded-lg border border-slate-300 bg-white px-4 font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-60 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800">{loading ? t('staffInteraction.loading') : t('staffInteraction.refresh')}</button>
            </header>
            {error && <p role="alert" className="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">{error}</p>}
            {message && <p role="status" className="mb-4 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-200">{message}</p>}
            <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-900 sm:p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3"><div><h2 className="text-xl font-bold">{t('staffInteraction.kitchen')}</h2><p className="mt-1 text-sm text-slate-500 dark:text-slate-400">{t('staffInteraction.dueCount', { count: orders.length })}</p></div>
                    <button type="button" onClick={dispatchAll} disabled={busy || loading || orders.length === 0} className="min-h-11 rounded-lg bg-red-600 px-5 font-bold text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50">{busy ? t('staffInteraction.sending') : t('staffInteraction.dispatchAll')}</button>
                </div>
                {loading ? <p className="py-8 text-center text-slate-500">{t('staffInteraction.loading')}</p> : orders.length === 0 ? <p className="rounded-xl bg-slate-50 p-6 text-center text-slate-500 dark:bg-slate-800 dark:text-slate-300">{t('staffInteraction.noDueOrders')}</p> : (
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">{orders.map((order) => (
                        <article key={order.order_id} className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-slate-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-slate-100">
                            <div className="flex items-start justify-between gap-2"><strong className="text-lg">{order.bill_id}</strong><span className="rounded-full bg-white/80 px-2 py-1 text-xs font-semibold dark:bg-slate-900/70">{order.order_type === 'delivery' ? t('staffInteraction.delivery') : t('staffInteraction.booking')}</span></div>
                            <p className="mt-1 text-sm">{t('staffInteraction.customer')}: {order.username || '—'}</p><p className="text-sm">{t('staffInteraction.dueAt')}: {formatDateTime(order.preparation_estimated_at)}</p>
                            <ul className="mt-3 space-y-1 border-t border-amber-200/70 pt-2 text-sm dark:border-amber-900">{order.items.map((item) => <li key={item.order_item_id}>{i18n.resolvedLanguage?.startsWith('en') ? item.dish_name_en || item.dish_name : item.dish_name} ×{item.quantity}</li>)}</ul>
                        </article>
                    ))}</div>
                )}
            </section>
            <section className="mt-6 rounded-2xl border border-orange-200 bg-white p-4 shadow-sm dark:border-orange-900 dark:bg-slate-900 sm:p-6">
                <div className="mb-4"><h2 className="text-xl font-bold text-orange-800 dark:text-orange-200">{t('staffInteraction.stockShortages')}</h2><p className="mt-1 text-sm text-slate-500 dark:text-slate-400">{t('staffInteraction.stockShortagesHelp')}</p></div>
                {shortages.length === 0 ? <p className="rounded-xl bg-slate-50 p-5 text-center text-sm text-slate-500 dark:bg-slate-800 dark:text-slate-300">{t('staffInteraction.noShortages')}</p> : <div className="space-y-3">{shortages.map((row) => (
                    <article key={row.order_id} className="rounded-xl border border-orange-200 bg-orange-50 p-4 dark:border-orange-900 dark:bg-orange-950/30">
                        <h3 className="font-bold">{t('staffInteraction.order')} {row.bill_id || row.order_id} · {row.username || '—'}</h3>
                        {row.stock_issue?.message && <p className="mt-1 text-sm">{row.stock_issue.message}</p>}
                        {row.stock_issue?.blocked_by_order_id && <p className="mt-1 text-sm">{t('staffInteraction.blockedBy', { orderId: row.stock_issue.blocked_by_order_id })}</p>}
                        <ul className="mt-2 space-y-1 text-sm">{(row.stock_issue?.out_of_stock || []).map((issue, index) => <li key={`${issue.ingredient_id}-${index}`}>{ingredientName(issue)}: {t('staffInteraction.needStock', { requested: issue.requested, available: issue.available, unit: issue.unit || '' })}</li>)}</ul>
                    </article>
                ))}</div>}
            </section>
            <section className="mt-6" aria-label={t('orders.shipperDispatch')}>
                <AdminShipperDispatchSection />
            </section>
        </main>
    );
};

export default AdminStaffInteractionPage;
