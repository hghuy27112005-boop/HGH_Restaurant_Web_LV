import React, { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../../services/api';
import { formatCurrency } from '../../../utils/formatCurrency.js';

const AdminRefundsTab = () => {
    const { t } = useTranslation();
    const [rows, setRows] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [busy, setBusy] = useState(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const response = await adminAPI.refunds.getAll();
            setRows(response?.data?.data?.data || []);
            setError('');
        } catch (requestError) {
            setError(requestError?.response?.data?.message || t('refunds.adminLoadFailed'));
        } finally { setLoading(false); }
    }, [t]);

    useEffect(() => { load(); }, [load]);

    const run = async (key, action) => {
        setBusy(key); setError(''); setMessage('');
        try {
            const response = await action();
            await load();
            setMessage(response?.data?.message || t('refunds.adminUpdated'));
        } catch (requestError) {
            setError(requestError?.response?.data?.message || t('refunds.adminActionFailed'));
        } finally { setBusy(null); }
    };

    const dt = (value) => value ? new Date(value).toLocaleString() : '—';

    return (
        <div className="refund-admin-page space-y-5">
            {error && <div role="alert" className="refund-error rounded-lg p-3">{error}</div>}
            {message && <div role="status" className="refund-success rounded-lg p-3">{message}</div>}
            <section className="refund-admin-panel rounded-xl border p-4 sm:p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div><h2 className="text-lg font-bold">{t('refunds.adminTitle')}</h2><p className="mt-1 text-sm refund-admin-muted">{t('refunds.adminHelp')}</p></div>
                    <button type="button" onClick={load} disabled={loading || !!busy} className="refund-admin-action refund-admin-action-secondary min-h-11 rounded-lg border px-4 font-semibold">{loading ? t('refunds.loading') : t('refunds.refresh')}</button>
                </div>
                {loading ? <p>{t('refunds.loading')}</p> : rows.length === 0 ? <p className="refund-empty rounded-lg p-5 text-center">{t('refunds.empty')}</p> :
                    <div className="space-y-4">{rows.map((refund) => <article key={refund.refund_request_id} className="refund-admin-row min-w-0 rounded-lg border p-4">
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <div><p className="refund-admin-muted text-xs">{t('refunds.order')}</p><p className="break-all font-semibold">{refund.order_id}</p></div>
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
                        {['pending', 'processing', 'failed'].includes(refund.status) && <button type="button" disabled={!!busy} onClick={() => run(`send-${refund.refund_request_id}`, () => adminAPI.refunds.complete(refund.refund_request_id))} className="refund-admin-action mt-4 min-h-11 rounded-lg px-4 font-semibold">
                            {busy === `send-${refund.refund_request_id}` ? t('refunds.loading') : refund.status === 'pending' ? t('refunds.sendToVnpay') : t('refunds.retryVnpay')}
                        </button>}
                    </article>)}</div>}
            </section>
        </div>
    );
};

export default AdminRefundsTab;
