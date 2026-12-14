import React, { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Pagination } from './orderTools';
import { adminAPI } from '../../../services/api';
import { formatCurrency } from '../../../utils/formatCurrency.js';
import { Modal } from '../../../components/Shared';

const AdminRefundsTab = () => {
    const { t } = useTranslation();
    const [rows, setRows] = useState([]);
    const [page, setPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [successMessage, setSuccessMessage] = useState('');
    const [busy, setBusy] = useState(null);
    const [invoiceInput, setInvoiceInput] = useState('');
    const [invoiceFilter, setInvoiceFilter] = useState('');

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const response = await adminAPI.refunds.getAll({ page, bill_id: invoiceFilter || undefined });
            setRows(response?.data?.data?.data || []);
            setLastPage(response?.data?.data?.last_page || 1);
            setError('');
        } catch (requestError) {
            setError(requestError?.response?.data?.message || t('refunds.adminLoadFailed'));
        } finally { setLoading(false); }
    }, [t, page, invoiceFilter]);

    useEffect(() => { load(); }, [load]);

    useEffect(() => {
        const refundId = new URLSearchParams(window.location.search).get('refund_result');
        if (!refundId) return;
        adminAPI.refunds.getAll({ refund_request_id: refundId, page: 1 }).then((response) => {
            const refund = response?.data?.data?.data?.[0];
            if (!refund || !['refunded', 'refund_received'].includes(refund.status)) return;
            setSuccessMessage(t('refunds.refundRecorded', {
                orderType: t(refund.order_type === 'delivery' ? 'refunds.orderTypes.delivery' : 'refunds.orderTypes.booking'),
                billId: refund.bill_id || refund.order_id,
                username: refund.customer || '—',
            }));
            const url = new URL(window.location.href);
            url.searchParams.delete('refund_result');
            window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
        }).catch(() => {});
    }, [t]);

    const run = async (key, action) => {
        setBusy(key); setError(''); setMessage('');
        try {
            const response = await action();
            if (response.data?.payment_url) { window.location.assign(response.data.payment_url); return; }
            await load();
            if (response?.data?.refund_completed?.message) setSuccessMessage(response.data.refund_completed.message);
            else setMessage(response?.data?.message || t('refunds.adminUpdated'));
        } catch (requestError) {
            setError(requestError?.response?.data?.message || t('refunds.adminActionFailed'));
        } finally { setBusy(null); }
    };

    const dt = (value) => value ? new Date(value).toLocaleString() : '—';

    return (
        <div className="refund-admin-page space-y-5">
            <form onSubmit={(event) => { event.preventDefault(); setPage(1); setInvoiceFilter(invoiceInput.trim()); }} className="flex flex-wrap items-center gap-2 rounded-xl border bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
                <input value={invoiceInput} onChange={(event) => setInvoiceInput(event.target.value)} inputMode="numeric" maxLength={20} aria-label={t('refunds.searchInvoice')} placeholder={t('refunds.searchInvoice')} className="min-h-11 w-full max-w-xs rounded-lg border px-3 dark:border-gray-600 dark:bg-gray-800" />
                <button type="submit" className="min-h-11 rounded-lg bg-red-600 px-5 font-semibold text-white hover:bg-red-700">{t('refunds.search')}</button>
            </form>
            {message && <div role="status" className="refund-success rounded-lg p-3">{message}</div>}
            <section className="refund-admin-panel rounded-xl border p-4 sm:p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div><h2 className="text-lg font-bold">{t('refunds.adminTitle')}</h2><p className="mt-1 text-sm refund-admin-muted">{t('refunds.adminHelp')}</p></div>
                    <button type="button" onClick={load} disabled={loading || !!busy} className="refund-admin-action refund-admin-action-secondary min-h-11 rounded-lg border px-4 font-semibold">{loading ? t('refunds.loading') : t('refunds.refresh')}</button>
                </div>
                {loading ? <p>{t('refunds.loading')}</p> : rows.length === 0 ? <p className="refund-empty rounded-lg p-5 text-center">{t('refunds.empty')}</p> :
                    <div className="space-y-4">{rows.map((refund) => <article key={refund.refund_request_id} className="refund-admin-row min-w-0 rounded-lg border p-4">
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <div><p className="refund-admin-muted text-xs">{t('refunds.invoice')}</p><p className="break-all font-semibold">{refund.bill_id || refund.order_id}</p></div>
                            <div><p className="refund-admin-muted text-xs">{t('refunds.customer')}</p><p>{refund.customer || '—'}</p></div>
                            <div><p className="refund-admin-muted text-xs">{t('refunds.status')}</p><p className="font-semibold">{formatCurrency(refund.amount)} · {t(`refunds.statuses.${refund.status}`)}</p></div>
                        </div>
                        <div className="refund-admin-reference mt-3 rounded p-3 text-sm">
                            <p>{t('refunds.requestedAt')}: {dt(refund.requested_at)}</p>
                            {refund.processing_at && <p>{t('refunds.processingAt')}: {dt(refund.processing_at)}</p>}
                            {refund.original_txn_ref && <p className="break-all">{t('refunds.originalTxnRef')}: {refund.original_txn_ref}</p>}
                            {refund.original_transaction_no && <p>{t('refunds.originalTransactionNo')}: {refund.original_transaction_no}</p>}
                            {refund.bank_account_number && <p>{t('refunds.bankAccountNumber')}: {refund.bank_account_number}</p>}
                            {refund.bank_name && <p>{t('refunds.bankName')}: {refund.bank_name}</p>}
                            {refund.account_holder_name && <p>{t('refunds.accountHolderName')}: {refund.account_holder_name}</p>}
                            {refund.refunded_at && <p>{t('refunds.refundedAt')}: {dt(refund.refunded_at)}</p>}
                            {refund.received_at && <p>{t('refunds.receivedAt')}: {dt(refund.received_at)}</p>}
                        </div>
                        {refund.request_reason && <p className="refund-admin-muted mt-2 text-sm">{t('refunds.reason')}: {refund.request_reason}</p>}
                        {refund.failure_reason && <p className="refund-error-text mt-2 text-sm">{refund.failure_reason}</p>}
                        {refund.status === 'processing' && <p role="status" className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">{t('refunds.reconciliationRequired')}</p>}
                        {['pending', 'failed'].includes(refund.status) && <button type="button" disabled={!!busy} onClick={() => run(`send-${refund.refund_request_id}`, () => adminAPI.refunds.complete(refund.refund_request_id))} className="refund-admin-action mt-4 min-h-11 rounded-lg px-4 font-semibold">
                            {busy === `send-${refund.refund_request_id}` ? t('refunds.loading') : refund.status === 'pending' ? t('refunds.sendToVnpay') : t('refunds.retryVnpay')}
                        </button>}
                    </article>)}</div>}
                <Pagination currentPage={page} lastPage={lastPage} onChange={setPage} />
            </section>
            <Modal isOpen={!!error} title="Thông báo" onClose={() => setError('')} showHeaderClose showFooterClose={false} zIndexOverride={1200}>
                <p role="alert">{error}</p>
            </Modal>
            <Modal isOpen={!!successMessage} title={t('refunds.successTitle')} onClose={() => setSuccessMessage('')} showHeaderClose showFooterClose zIndexOverride={1200}>
                <p role="status">{successMessage}</p>
            </Modal>
        </div>
    );
};

export default AdminRefundsTab;
