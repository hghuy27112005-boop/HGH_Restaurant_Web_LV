import React, { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../../services/api';
import { formatCurrency } from '../../../utils/formatCurrency.js';

export default function AdminTransferQueue() {
    const { t } = useTranslation();
    const [rows, setRows] = useState([]);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(null);
    const load = useCallback(async () => {
        try { const { data } = await adminAPI.bookings.transferQueue(); setRows(data?.data?.data || []); setError(''); }
        catch (e) { setError(e.response?.data?.message || t('bookingTransfer.queueLoadFailed')); }
    }, [t]);
    useEffect(() => { load(); }, [load]);
    const accept = async (id) => {
        setBusy(id); setError('');
        try { await adminAPI.bookings.reviewTransfer(id, 'accept'); await load(); }
        catch (e) { setError(e.response?.data?.message || t('bookingTransfer.queueActionFailed')); }
        finally { setBusy(null); }
    };
    return <section className="space-y-4 rounded-xl border bg-white p-4 dark:border-gray-700 dark:bg-gray-900 sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-3"><h2 className="text-xl font-bold">{t('bookingTransfer.queueTitle')}</h2><button type="button" onClick={load} className="min-h-11 rounded border px-4">{t('refunds.refresh')}</button></div>
        {error && <p role="alert" className="rounded bg-red-50 p-3 text-red-800 dark:bg-red-950 dark:text-red-200">{error}</p>}
        {rows.length === 0 ? <p className="rounded border p-5 text-center text-gray-600 dark:border-gray-700 dark:text-gray-300">{t('bookingTransfer.queueEmpty')}</p> : <div className="space-y-3">{rows.map(row => <article key={row.transfer_id} className="rounded-lg border p-4 dark:border-gray-700">
            <div className="grid gap-3 sm:grid-cols-2"><div><p className="text-xs text-gray-500">{t('refunds.order')}</p><p className="break-all font-semibold">{row.order_id}</p></div><div><p className="text-xs text-gray-500">{t('refunds.customer')}</p><p>{row.order?.user?.username || '—'}</p></div><div><p className="text-xs text-gray-500">{t('orders.transferAddress')}</p><p className="break-words">{row.address}</p></div><div><p className="text-xs text-gray-500">{t('orders.transferReason')}</p><p className="break-words">{row.request_reason || '—'}</p></div></div>
            <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">{new Date(row.requested_at).toLocaleString()} · {formatCurrency(row.order?.bill?.total_price || 0)}</p>
            <button type="button" disabled={!!busy} onClick={() => accept(row.transfer_id)} className="mt-3 min-h-11 rounded bg-green-700 px-4 font-semibold text-white disabled:opacity-50">{busy === row.transfer_id ? t('refunds.loading') : t('bookingTransfer.accept')}</button>
        </article>)}</div>}
    </section>;
}
