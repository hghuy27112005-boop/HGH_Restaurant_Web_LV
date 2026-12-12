import React, { useCallback, useEffect, useState } from 'react';
import { adminAPI } from '../../../services/api';
import { translateDishName } from '../../../dishTranslations';
import i18n from '../../../i18n';

const AdminShipperDispatchSection = () => {
    const [rows, setRows] = useState([]);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const refresh = useCallback(async () => {
        const response = await adminAPI.deliveries.getDispatchQueue();
        setRows(response.data?.data || []);
    }, []);
    useEffect(() => { refresh().catch(() => setMessage(i18n.t('orders.shipperQueueLoadFailed'))); }, [refresh]);

    const publish = async () => {
        setBusy(true); setMessage('');
        try {
            const response = await adminAPI.deliveries.dispatchAllToCouriers();
            setMessage(i18n.t('orders.shipperPublished', { count: response.data?.published || 0 }));
            await refresh();
        } catch (error) { setMessage(error.response?.data?.message || i18n.t('orders.shipperPublishFailed')); }
        finally { setBusy(false); }
    };

    return <section className="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900 sm:p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <div><h2 className="text-lg font-bold text-gray-900 dark:text-white">{i18n.t('orders.shipperDispatch')}</h2><p className="text-sm text-gray-600 dark:text-gray-300">{i18n.t('orders.shipperDispatchHint')}</p></div>
            <button type="button" disabled={busy || rows.length === 0} onClick={publish} className="min-h-11 rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 disabled:opacity-50">{i18n.t('orders.publishAll')}</button>
        </div>
        {message && <p role="status" className="mt-3 text-sm text-gray-700 dark:text-gray-200">{message}</p>}
        {rows.length === 0 ? <p className="mt-4 rounded-lg bg-gray-50 p-4 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">{i18n.t('orders.noPreparedUnpublished')}</p> : <ul className="mt-4 space-y-3">{rows.map(row => <li key={row.delivery_id} className="rounded-lg border border-amber-300 bg-amber-50 p-3 dark:border-amber-800 dark:bg-amber-950/30">
            <div className="flex flex-wrap justify-between gap-2 font-semibold"><span>{row.order?.bill?.bill_id || row.order_id}</span><span>{row.order?.user?.username || '—'}</span></div>
            <p className="mt-1 break-words text-sm text-gray-700 dark:text-gray-200">{row.address}</p>
            <p className="mt-1 text-xs text-gray-600 dark:text-gray-300">{(row.order?.items || []).map(item => `${translateDishName(item.dish, i18n.language)} × ${item.quantity}`).join(' · ')}</p>
        </li>)}</ul>}
    </section>;
};

export default AdminShipperDispatchSection;
