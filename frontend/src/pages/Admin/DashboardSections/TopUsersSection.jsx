import React, { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../../services/api';
import { ErrorMessage, TableLoading } from '../../../components/Shared';
import { YEAR_OPTIONS, MONTH_OPTIONS, fmtMoney, extractError } from './helpers';

const TopUsersSection = () => {
    const { t } = useTranslation();
    const now = new Date();
    const [year, setYear] = useState(now.getFullYear());
    const [month, setMonth] = useState(now.getMonth() + 1);
    const [rows, setRows] = useState([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        let cancelled = false;
        (async () => {
            try {
                setError(null);
                setLoading(true);
                const response = await adminAPI.dashboard.topUsers({ year, month });
                if (!cancelled) setRows(response?.data?.data || []);
            } catch (err) {
                if (!cancelled) {
                    setError(extractError(err, t('dashboardMetrics.topUsersLoadFailed')));
                    setRows([]);
                }
            } finally {
                if (!cancelled) setLoading(false);
            }
        })();
        return () => { cancelled = true; };
    }, [year, month, t]);

    const selectClass = 'min-h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm';
    return (
        <div>
            {error && <ErrorMessage message={error} onClose={() => setError(null)} />}
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <select value={year} onChange={(e) => setYear(Number(e.target.value))} className={selectClass} aria-label={t('dashboardMetrics.year')}>
                    {YEAR_OPTIONS.map((value) => <option key={value} value={value}>{value}</option>)}
                </select>
                <select value={month} onChange={(e) => setMonth(Number(e.target.value))} className={selectClass} aria-label={t('dashboardMetrics.month')}>
                    {MONTH_OPTIONS.map((value) => <option key={value} value={value}>{t('dashboardMetrics.monthShort', { month: String(value).padStart(2, '0') })}</option>)}
                </select>
            </div>

            {loading ? <TableLoading /> : rows.length ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-red-600 text-white">
                            <tr>
                                <th className="whitespace-nowrap px-3 py-2 text-left">{t('dashboardMetrics.customerId')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-left">{t('dashboardMetrics.customerName')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-left">{t('dashboardMetrics.phone')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-right">{t('dashboardMetrics.bookingSpend')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-right">{t('dashboardMetrics.deliverySpend')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-right">{t('dashboardMetrics.totalSpend')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.user_id} className="border-b hover:bg-gray-50">
                                    <td className="px-3 py-2">{row.user_id}</td>
                                    <td className="px-3 py-2 font-semibold">{row.username}</td>
                                    <td className="px-3 py-2">{row.phone || '—'}</td>
                                    <td className="px-3 py-2 text-right">{fmtMoney(row.booking_spent)}</td>
                                    <td className="px-3 py-2 text-right">{fmtMoney(row.delivery_spent)}</td>
                                    <td className="px-3 py-2 text-right font-bold">{fmtMoney(row.total_spent)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="p-6 text-center text-gray-500">{t('dashboardMetrics.noData')}</div>
            )}
        </div>
    );
};

export default TopUsersSection;
