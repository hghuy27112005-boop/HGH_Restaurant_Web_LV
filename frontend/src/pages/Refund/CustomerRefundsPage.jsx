import React, { useCallback, useEffect, useState } from 'react';
import { Pagination } from '../Admin/Orders/orderTools';
import i18n from '../../i18n.js';
import { refundAPI } from '../../services/api.js';
import { formatCurrency } from '../../utils/formatCurrency.js';

const dateTime = (value) => value
    ? new Date(value).toLocaleString(i18n.language.startsWith('en') ? 'en-US' : 'vi-VN')
    : '—';

export default function CustomerRefundsPage() {
    const [rows, setRows] = useState([]);
    const [page, setPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const response = await refundAPI.mine({ page });
            setRows(response.data?.data?.data || []);
            setLastPage(response.data?.data?.last_page || 1);
            setError('');
        } catch (requestError) {
            setError(requestError.response?.data?.message || i18n.t('refunds.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [page]);

    useEffect(() => { load(); }, [load]);

    const confirmReceived = async (refundId) => {
        setBusy(refundId);
        setError('');
        try {
            await refundAPI.confirmReceived(refundId);
            await load();
        } catch (requestError) {
            setError(requestError.response?.data?.message || i18n.t('refunds.confirmFailed'));
        } finally {
            setBusy(null);
        }
    };

    return (
        <main className="mx-auto min-h-[60vh] max-w-5xl px-4 py-6 sm:px-6">
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="text-xl font-bold text-gray-900 dark:text-gray-100">{i18n.t('refunds.title')}</h2>
                    <p className="mt-1 text-sm text-gray-600 dark:text-gray-300">{i18n.t('refunds.help')}</p>
                </div>
                <button type="button" onClick={load} disabled={loading || !!busy} className="min-h-11 rounded-lg border border-red-600 px-4 font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50 dark:text-red-300 dark:hover:bg-red-950">
                    {i18n.t('refunds.refresh')}
                </button>
            </div>
            {error && <div role="alert" className="mb-4 rounded-lg border border-red-300 bg-red-50 p-3 text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">{error}</div>}
            {loading ? <p aria-live="polite" className="rounded-xl border bg-white p-6 text-center text-gray-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">{i18n.t('refunds.loading')}</p>
                : rows.length === 0 ? <p className="rounded-xl border bg-white p-6 text-center text-gray-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">{i18n.t('refunds.empty')}</p>
                    : <div className="space-y-3">{rows.map((row) => <article key={row.refund_request_id} className="min-w-0 rounded-xl border bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div className="min-w-0">
                                <h3 className="break-all font-semibold text-gray-900 dark:text-gray-100">{i18n.t('refunds.invoice')} {row.order?.bill?.bill_id || row.order_id}</h3>
                                <p className="mt-1 text-sm text-gray-600 dark:text-gray-300">{i18n.t('refunds.status')}: <strong>{i18n.t(`refunds.statuses.${row.status}`)}</strong></p>
                                <p className="mt-1 text-sm text-gray-600 dark:text-gray-300">{i18n.t('refunds.requestedAt')}: {dateTime(row.requested_at)}</p>
                                {row.request_reason && <p className="mt-2 whitespace-pre-wrap text-sm text-gray-600 dark:text-gray-300">{i18n.t('refunds.reason')}: {row.request_reason}</p>}
                                {row.failure_reason && <p className="mt-2 text-sm text-red-700 dark:text-red-300">{row.failure_reason}</p>}
                                {row.refunded_at && <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">{i18n.t('refunds.refundedAt')}: {dateTime(row.refunded_at)}</p>}
                            </div>
                            <div className="shrink-0 sm:text-right">
                                <p className="text-lg font-bold text-gray-900 dark:text-gray-100">{formatCurrency(row.amount)}</p>
                                {row.status === 'refunded' && <button type="button" onClick={() => confirmReceived(row.refund_request_id)} disabled={!!busy} className="mt-3 min-h-11 rounded-lg bg-red-600 px-4 font-semibold text-white hover:bg-red-700 disabled:opacity-50">
                                    {busy === row.refund_request_id ? i18n.t('refunds.loading') : i18n.t('refunds.confirmReceived')}
                                </button>}
                            </div>
                        </div>
                    </article>)}</div>}
            <Pagination currentPage={page} lastPage={lastPage} onChange={setPage} />
        </main>
    );
}
