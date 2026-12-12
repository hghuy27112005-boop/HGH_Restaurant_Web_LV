import React, { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import i18n from '../../../i18n.js';
import { adminAPI } from '../../../services/api';
import { ErrorMessage, TableLoading } from '../../../components/Shared';
import { fmtMoney, extractError } from './helpers';

const fmtDate = (value) => {
    const [year, month, day] = String(value).split('-');
    return new Date(Number(year), Number(month) - 1, Number(day))
        .toLocaleDateString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN');
};

const HolidaysSection = () => {
    const { t } = useTranslation();
    const [rows, setRows] = useState([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        let cancelled = false;
        (async () => {
            try {
                setError(null);
                setLoading(true);
                const response = await adminAPI.dashboard.holidays();
                if (!cancelled) setRows(response?.data?.data || []);
            } catch (err) {
                if (!cancelled) {
                    setError(extractError(err, t('dashboardMetrics.holidaysLoadFailed')));
                    setRows([]);
                }
            } finally {
                if (!cancelled) setLoading(false);
            }
        })();
        return () => { cancelled = true; };
    }, [t]);

    return (
        <div>
            {error && <ErrorMessage message={error} onClose={() => setError(null)} />}
            {loading ? <TableLoading /> : rows.length ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-red-600 text-white">
                            <tr>
                                <th className="whitespace-nowrap px-3 py-2 text-left">{t('dashboardMetrics.rowNumber')}</th>
                                <th className="min-w-40 px-3 py-2 text-left">{t('dashboardMetrics.holidayName')}</th>
                                <th className="min-w-44 px-3 py-2 text-left">{t('dashboardMetrics.holidayPeriod')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-right">{t('dashboardMetrics.days')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-right">{t('dashboardMetrics.revenuePerDay')}</th>
                                <th className="whitespace-nowrap px-3 py-2 text-right">{t('dashboardMetrics.totalRevenue')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row, index) => (
                                <tr key={`${row.name}-${row.start_date}`} className="border-b hover:bg-gray-50">
                                    <td className="px-3 py-2 font-bold text-red-600">{index + 1}</td>
                                    <td className="px-3 py-2 font-semibold">{i18n.t(row.name, { ns: 'legacy', keySeparator: false })}</td>
                                    <td className="whitespace-nowrap px-3 py-2">{row.start_date === row.end_date ? fmtDate(row.start_date) : `${fmtDate(row.start_date)} – ${fmtDate(row.end_date)}`}</td>
                                    <td className="px-3 py-2 text-right">{Number(row.days).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN')}</td>
                                    <td className="px-3 py-2 text-right">{fmtMoney(row.daily_revenue)}</td>
                                    <td className="px-3 py-2 text-right font-bold">{fmtMoney(row.revenue)}</td>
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

export default HolidaysSection;
