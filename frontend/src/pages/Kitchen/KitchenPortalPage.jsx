import React, { useCallback, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { kitchenAPI } from '../../services/api';
import { useAuthContext } from '../../context/AuthContext';

const KitchenPortalPage = () => {
    const { t, i18n } = useTranslation();
    const { user, logout } = useAuthContext();
    const [orders, setOrders] = useState({ waiting: [], cooking: [] });
    const [activeModal, setActiveModal] = useState(null);
    const [recipe, setRecipe] = useState(null);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const loadSequenceRef = useRef(0);
    const loadInFlightRef = useRef(false);
    const english = i18n.resolvedLanguage?.startsWith('en');

    const load = useCallback(async (force = false) => {
        if (loadInFlightRef.current && !force) return;
        loadInFlightRef.current = true;
        const requestSequence = ++loadSequenceRef.current;
        try {
            const response = await kitchenAPI.getOrders();
            if (requestSequence !== loadSequenceRef.current) return;
            setOrders({ waiting: response.data?.waiting || [], cooking: response.data?.cooking || [] });
            setError('');
        } catch (requestError) {
            if (requestSequence === loadSequenceRef.current) setError(requestError.response?.data?.message || t('kitchen.loadFailed'));
        } finally {
            if (requestSequence === loadSequenceRef.current) {
                loadInFlightRef.current = false;
                setLoading(false);
            }
        }
    }, [t]);

    useEffect(() => {
        load(true);
        const timer = window.setInterval(load, 8000);
        return () => window.clearInterval(timer);
    }, [load]);

    const acceptAll = async () => {
        setBusy(true); setError(''); setMessage('');
        try {
            const response = await kitchenAPI.acceptAll();
            const accepted = response.data?.accepted_order_ids?.length || 0;
            const shortageMessage = response.data?.shortage?.message;
            if (shortageMessage) setError(shortageMessage);
            else setMessage(t('kitchen.acceptedCount', { count: accepted }));
            await load(true);
        } catch (requestError) {
            setError(requestError.response?.data?.message || t('kitchen.acceptFailed'));
        } finally { setBusy(false); }
    };

    const markPrepared = async (orderId, itemId) => {
        setBusy(true); setError('');
        try {
            await kitchenAPI.markItemPrepared(orderId, itemId);
            await load(true);
        } catch (requestError) {
            setError(requestError.response?.data?.message || t('kitchen.itemUpdateFailed'));
        } finally { setBusy(false); }
    };

    const completeOrder = async (orderId) => {
        setBusy(true); setError('');
        try {
            await kitchenAPI.completeOrder(orderId);
            setMessage(t('kitchen.orderCompleted'));
            await load(true);
        } catch (requestError) {
            setError(requestError.response?.data?.message || t('kitchen.completeFailed'));
        } finally { setBusy(false); }
    };

    const itemName = (item) => english ? item.dish_name_en || item.dish_name : item.dish_name || item.dish_name_en;
    const orderReady = (order) => order.items.length > 0 && order.items.every((item) => item.prepared_quantity >= item.quantity);
    const modalTitle = activeModal === 'waiting' ? t('kitchen.waitingOrders') : t('kitchen.cookingOrders');

    const renderOrderNote = (order, cooking) => (
        <article key={order.order_id} className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-slate-900 shadow-sm dark:border-amber-800 dark:bg-amber-950/50 dark:text-slate-100">
            <div className="mb-3 border-b border-amber-200 pb-2 dark:border-amber-800"><p className="text-xs font-medium text-amber-800 dark:text-amber-200">{t('kitchen.invoice')}</p><h3 className="break-all text-xl font-black">{order.bill_id}</h3></div>
            <ul className="space-y-3">
                {order.items.map((item) => {
                    const remaining = Math.max(0, item.quantity - item.prepared_quantity);
                    const finished = remaining === 0;
                    return (
                        <li key={item.order_item_id} className={'rounded-lg border p-3 ' + (finished ? 'border-slate-200 bg-slate-100/80 text-slate-500 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-400' : 'border-amber-200 bg-white/80 dark:border-amber-800 dark:bg-slate-900/70')}>
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <span className={'font-semibold ' + (finished ? 'line-through decoration-slate-400/60' : '')}>{itemName(item)} ×{cooking ? remaining : item.quantity}</span>
                                {cooking && <div className="flex flex-wrap gap-2">
                                    <button type="button" onClick={() => setRecipe({ order, item })} className="min-h-10 rounded-lg border border-blue-600 px-3 text-sm font-bold text-blue-700 hover:bg-blue-50 dark:border-blue-400 dark:text-blue-300 dark:hover:bg-blue-950">{t('kitchen.recipe')}</button>
                                    <button type="button" disabled={busy || finished} onClick={() => markPrepared(order.order_id, item.order_item_id)} className="min-h-10 rounded-lg bg-green-700 px-3 text-sm font-bold text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600 dark:disabled:bg-slate-700 dark:disabled:text-slate-400">{t('kitchen.cookedOne')}</button>
                                </div>}
                            </div>
                        </li>
                    );
                })}
            </ul>
            {cooking && orderReady(order) && <button type="button" disabled={busy} onClick={() => completeOrder(order.order_id)} className="mt-4 min-h-11 w-full rounded-lg bg-red-600 px-4 font-bold text-white hover:bg-red-700 disabled:opacity-60">{t('kitchen.completeOrder')}</button>}
        </article>
    );

    return (
        <div className="min-h-screen bg-gradient-to-br from-slate-100 to-amber-50 px-4 py-5 dark:from-slate-950 dark:to-slate-900 sm:px-8 sm:py-8">
            <div className="mx-auto max-w-5xl">
                <header className="mb-8 flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white/90 p-4 shadow-sm dark:border-slate-800 dark:bg-slate-900/90 sm:p-6">
                    <div className="flex items-center gap-3"><img src="/hgh-apple.png" alt="HGH" className="h-12 w-12 object-contain" /><div><p className="text-xs font-bold uppercase tracking-widest text-red-600 dark:text-red-300">HGH Restaurant</p><h1 className="text-2xl font-black">{t('kitchen.title')}</h1><p className="text-sm text-slate-500 dark:text-slate-400">{user?.username}</p></div></div>
                    <button type="button" onClick={logout} className="min-h-11 rounded-lg border border-slate-300 px-4 font-semibold hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-800">{t('common.logout')}</button>
                </header>

                {error && <p role="alert" className="mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">{error}</p>}
                {message && <p role="status" className="mb-4 rounded-xl border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-200">{message}</p>}
                <div className="grid gap-4 sm:grid-cols-2">
                    <button type="button" onClick={() => setActiveModal('waiting')} className="min-h-36 rounded-2xl border border-amber-300 bg-amber-100 p-6 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:border-amber-800 dark:bg-amber-950/60">
                        <span className="flex items-center justify-between gap-3"><span><i className="fas fa-inbox mr-2 text-amber-700 dark:text-amber-300" aria-hidden="true" /><span className="text-xl font-black">{t('kitchen.waitingOrders')}</span></span><span className="rounded-full bg-amber-700 px-3 py-1 text-sm font-bold text-white">{orders.waiting.length}</span></span>
                        <span className="mt-3 block text-sm text-slate-700 dark:text-slate-300">{t('kitchen.waitingDescription')}</span>
                    </button>
                    <button type="button" onClick={() => setActiveModal('cooking')} className="min-h-36 rounded-2xl border border-blue-300 bg-blue-50 p-6 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:border-blue-900 dark:bg-blue-950/30">
                        <span className="flex items-center justify-between gap-3"><span><i className="fas fa-fire-burner mr-2 text-blue-700 dark:text-blue-300" aria-hidden="true" /><span className="text-xl font-black">{t('kitchen.cookingOrders')}</span></span><span className="rounded-full bg-blue-700 px-3 py-1 text-sm font-bold text-white">{orders.cooking.length}</span></span>
                        <span className="mt-3 block text-sm text-slate-700 dark:text-slate-300">{t('kitchen.cookingDescription')}</span>
                    </button>
                </div>
                {loading && <p role="status" className="mt-5 text-center text-sm text-slate-500">{t('kitchen.loading')}</p>}
            </div>

            {activeModal && createPortal(
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-2 sm:p-6" onMouseDown={(event) => { if (event.target === event.currentTarget) setActiveModal(null); }}>
                    <section role="dialog" aria-modal="true" aria-label={modalTitle} className="flex max-h-[95vh] w-full max-w-6xl flex-col overflow-hidden rounded-2xl border border-slate-300 bg-slate-50 shadow-2xl dark:border-slate-700 dark:bg-slate-950">
                        <header className="flex items-center justify-between gap-3 bg-red-600 px-4 py-4 text-white sm:px-6"><div><p className="text-xs font-bold uppercase tracking-widest text-red-100">{t('kitchen.title')}</p><h2 className="text-xl font-black">{modalTitle}</h2></div><button type="button" onClick={() => setActiveModal(null)} aria-label={t('common.close')} className="min-h-10 min-w-10 rounded-lg text-2xl hover:bg-white/15">×</button></header>
                        <div className="flex-1 overflow-y-auto p-3 sm:p-5">
                            {(activeModal === 'waiting' ? orders.waiting : orders.cooking).length === 0
                                ? <p className="rounded-xl bg-white p-8 text-center text-slate-500 dark:bg-slate-900 dark:text-slate-300">{activeModal === 'waiting' ? t('kitchen.noWaitingOrders') : t('kitchen.noCookingOrders')}</p>
                                : <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">{(activeModal === 'waiting' ? orders.waiting : orders.cooking).map((order) => renderOrderNote(order, activeModal === 'cooking'))}</div>}
                        </div>
                        {activeModal === 'waiting' && <footer className="border-t border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900 sm:p-4"><button type="button" onClick={acceptAll} disabled={busy || orders.waiting.length === 0} className="min-h-12 w-full rounded-xl bg-green-700 px-4 font-black text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50">{busy ? t('kitchen.accepting') : t('kitchen.acceptAll')}</button></footer>}
                    </section>
                </div>, document.body
            )}

            {recipe && createPortal(
                <div className="fixed inset-0 z-[70] flex items-center justify-center bg-slate-950/80 p-3 sm:p-6" onMouseDown={(event) => { if (event.target === event.currentTarget) setRecipe(null); }}>
                    <section role="dialog" aria-modal="true" aria-label={t('kitchen.recipe')} className="max-h-[88vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-slate-300 bg-white shadow-2xl dark:border-slate-700 dark:bg-slate-900">
                        <header className="sticky top-0 flex items-center justify-between gap-3 border-b border-slate-200 bg-white/95 px-4 py-3 backdrop-blur dark:border-slate-700 dark:bg-slate-900/95"><h2 className="text-lg font-black">{itemName(recipe.item)}</h2><button type="button" onClick={() => setRecipe(null)} aria-label={t('common.close')} className="min-h-10 min-w-10 rounded-lg text-2xl hover:bg-slate-100 dark:hover:bg-slate-800">×</button></header>
                        <div className="space-y-5 p-4 sm:p-6">
                            <section><h3 className="font-bold text-red-700 dark:text-red-300">{t('kitchen.ingredients')}</h3><p className="mt-1 whitespace-pre-wrap text-sm">{english ? recipe.item.recipe?.ingredients_en || recipe.item.recipe?.ingredients || t('kitchen.recipeUnavailable') : recipe.item.recipe?.ingredients || recipe.item.recipe?.ingredients_en || t('kitchen.recipeUnavailable')}</p></section>
                            <section><h3 className="font-bold text-red-700 dark:text-red-300">{t('kitchen.amounts')}</h3>
                                {(recipe.item.recipe?.measurements || []).length === 0 ? <p className="mt-1 text-sm text-slate-500">{t('kitchen.amountsUnavailable')}</p> : <ul className="mt-2 space-y-2">{recipe.item.recipe.measurements.map((measurement, index) => <li key={`${measurement.ingredient_name}-${index}`} className="rounded-lg bg-slate-50 p-3 text-sm dark:bg-slate-800"><p className="font-semibold">{english ? measurement.ingredient_name_en || measurement.ingredient_name : measurement.ingredient_name || measurement.ingredient_name_en}</p><p>{t('kitchen.portionAmounts', { low: measurement.low ?? '—', standard: measurement.standard ?? '—', high: measurement.high ?? '—', unit: measurement.unit || '' })}</p></li>)}</ul>}
                            </section>
                            <section><h3 className="font-bold text-red-700 dark:text-red-300">{t('kitchen.instructions')}</h3><p className="mt-1 whitespace-pre-wrap text-sm">{english ? recipe.item.recipe?.instructions_en || recipe.item.recipe?.instructions || t('kitchen.recipeUnavailable') : recipe.item.recipe?.instructions || recipe.item.recipe?.instructions_en || t('kitchen.recipeUnavailable')}</p></section>
                        </div>
                    </section>
                </div>, document.body
            )}
        </div>
    );
};

export default KitchenPortalPage;
