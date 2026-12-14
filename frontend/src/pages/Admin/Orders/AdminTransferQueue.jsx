import React, { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../../services/api';
import { formatCurrency } from '../../../utils/formatCurrency.js';
import { Modal } from '../../../components/Shared';
import { Pagination } from './orderTools';

export default function AdminTransferQueue() {
    const { t } = useTranslation();
    const [rows, setRows] = useState([]);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(null);
    const [invoiceInput, setInvoiceInput] = useState('');
    const [invoiceFilter, setInvoiceFilter] = useState('');
    const [page, setPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const load = useCallback(async () => {
        try { const { data } = await adminAPI.bookings.transferQueue({ page, bill_id: invoiceFilter || undefined }); setRows(data?.data?.data || []); setLastPage(data?.data?.last_page || 1); setError(''); }
        catch (e) { setError(e.response?.data?.message || t('bookingTransfer.queueLoadFailed')); }
    }, [t, page, invoiceFilter]);
    useEffect(() => { load(); }, [load]);
    const accept = async (id) => {
        setBusy(id); setError('');
        try { await adminAPI.bookings.reviewTransfer(id, 'accept'); await load(); }
        catch (e) { setError(e.response?.data?.message || t('bookingTransfer.queueActionFailed')); }
        finally { setBusy(null); }
    };
    return <div className="space-y-4">
      <form onSubmit={(event) => { event.preventDefault(); setPage(1); setInvoiceFilter(invoiceInput.trim()); }} className="flex flex-wrap items-center gap-2 rounded-xl border bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
        <input value={invoiceInput} onChange={(event) => setInvoiceInput(event.target.value)} inputMode="numeric" maxLength={20} aria-label={t('refunds.searchInvoice')} placeholder={t('refunds.searchInvoice')} className="min-h-11 w-full max-w-xs rounded-lg border px-3 dark:border-gray-600 dark:bg-gray-800" />
        <button type="submit" className="min-h-11 rounded-lg bg-red-600 px-5 font-semibold text-white hover:bg-red-700">{t('refunds.search')}</button>
      </form>
      <section className="space-y-4 rounded-xl border bg-white p-4 dark:border-gray-700 dark:bg-gray-900 sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-3"><h2 className="text-xl font-bold">{t('bookingTransfer.queueTitle')}</h2><button type="button" onClick={load} className="min-h-11 rounded border px-4">{t('refunds.refresh')}</button></div>
        {rows.length === 0 ? <p className="rounded border p-5 text-center text-gray-600 dark:border-gray-700 dark:text-gray-300">{t('bookingTransfer.queueEmpty')}</p> : <div className="space-y-3">{rows.map(row => <article key={row.transfer_id} className="rounded-lg border p-4 dark:border-gray-700">
            <div className="grid gap-3 sm:grid-cols-2"><div><p className="text-xs text-gray-500">{t('refunds.invoice')}</p><p className="break-all font-semibold">{row.order?.bill?.bill_id || row.order_id}</p></div><div><p className="text-xs text-gray-500">{t('refunds.customer')}</p><p>{row.order?.user?.username || '—'}</p></div><div><p className="text-xs text-gray-500">{t('orders.transferAddress')}</p><p className="break-words">{row.address}</p></div><div><p className="text-xs text-gray-500">{t('orders.transferReason')}</p><p className="break-words">{row.request_reason || '—'}</p></div></div>
            <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">{new Date(row.requested_at).toLocaleString()} · {formatCurrency(row.order?.bill?.total_price || 0)}</p>
            <button type="button" disabled={!!busy} onClick={() => accept(row.transfer_id)} className="mt-3 min-h-11 rounded bg-green-700 px-4 font-semibold text-white disabled:opacity-50">{busy === row.transfer_id ? t('refunds.loading') : t('bookingTransfer.accept')}</button>
        </article>)}</div>}
        <Pagination currentPage={page} lastPage={lastPage} onChange={setPage} />
      </section>
      <Modal isOpen={!!error} title="Thông báo" onClose={() => setError('')} showHeaderClose showFooterClose={false} zIndexOverride={1200}><p role="alert">{error}</p></Modal>
    </div>;
}
