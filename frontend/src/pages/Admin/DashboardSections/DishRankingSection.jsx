import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../../services/api';
import { ErrorMessage, TableLoading } from '../../../components/Shared';
import { YEAR_OPTIONS, MONTH_OPTIONS, fmtMoney, extractError } from './helpers';
import { translateDishName } from '../../../dishTranslations';

const CURRENT_YEAR = new Date().getFullYear();
const CURRENT_MONTH = new Date().getMonth() + 1;
const DEFAULT_RANGE = { fromYear: CURRENT_YEAR, fromMonth: 1, toYear: CURRENT_YEAR, toMonth: CURRENT_MONTH };

const DishRankingSection = () => {
    const { t } = useTranslation();
    const [fromYear, setFromYear] = useState(DEFAULT_RANGE.fromYear);
    const [fromMonth, setFromMonth] = useState(DEFAULT_RANGE.fromMonth);
    const [toYear, setToYear] = useState(DEFAULT_RANGE.toYear);
    const [toMonth, setToMonth] = useState(DEFAULT_RANGE.toMonth);
    const [applied, setApplied] = useState(DEFAULT_RANGE);
    const [rows, setRows] = useState([]);
    const [sort, setSort] = useState({ key: 'stt', direction: 'desc' });
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    const valid = fromYear * 12 + fromMonth <= toYear * 12 + toMonth;

    useEffect(() => {
        let cancelled = false;
        (async () => {
            try {
                setError(null);
                setLoading(true);
                const response = await adminAPI.dashboard.dishRanking({
                    from_year: applied.fromYear,
                    from_month: applied.fromMonth,
                    to_year: applied.toYear,
                    to_month: applied.toMonth,
                });
                if (!cancelled) setRows(response?.data?.data || []);
            } catch (err) {
                if (!cancelled) {
                    setError(extractError(err, t('dashboardMetrics.dishTableLoadFailed')));
                    setRows([]);
                }
            } finally {
                if (!cancelled) setLoading(false);
            }
        })();
        return () => { cancelled = true; };
    }, [applied, t]);

    const selectClass = 'min-h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm';
    const apply = () => valid && setApplied({ fromYear, fromMonth, toYear, toMonth });
    const nf = (value) => Number(value || 0).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN');
    const sttByDishId = new Map([...rows].sort((a, b) => Number(a.dish_id) - Number(b.dish_id)).map((row, index) => [row.dish_id, index + 1]));
    const sortRows = [...rows].sort((a, b) => {
        let comparison;
        if (sort.key === 'stt') comparison = sttByDishId.get(a.dish_id) - sttByDishId.get(b.dish_id);
        else if (sort.key === 'dish') comparison = translateDishName(a).localeCompare(translateDishName(b), document.documentElement.lang === 'en' ? 'en' : 'vi');
        else comparison = Number(a[sort.key] || 0) - Number(b[sort.key] || 0);
        if (comparison === 0) comparison = Number(a.dish_id) - Number(b.dish_id);
        return sort.direction === 'desc' ? -comparison : comparison;
    });
    const sortBy = (key) => setSort((current) => ({
        key,
        direction: current.key === key && current.direction === 'desc' ? 'asc' : 'desc',
    }));
    const sortHeader = (key, label, align = 'left') => (
        <th aria-sort={sort.key === key ? (sort.direction === 'asc' ? 'ascending' : 'descending') : 'none'} className={`whitespace-nowrap px-3 py-2 ${align === 'right' ? 'text-right' : 'text-left'}`}>
            <button type="button" onClick={() => sortBy(key)} className="inline-flex min-h-8 items-center gap-1.5 rounded px-1 text-inherit hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-white">
                <span>{label}</span>
                <span aria-hidden="true" className="inline-flex flex-col items-center text-[8px] leading-[7px]">
                    <span className={sort.key === key && sort.direction === 'asc' ? 'opacity-100' : 'opacity-50'}>▲</span>
                    <span className={sort.key === key && sort.direction === 'desc' ? 'opacity-100' : 'opacity-50'}>▼</span>
                </span>
            </button>
        </th>
    );

    return (
        <div>
            {error && <ErrorMessage message={error} onClose={() => setError(null)} />}
            <div className="mb-4 flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-xs font-medium text-gray-600">
                    {t('dashboardMetrics.fromMonthYear')}
                    <span className="flex gap-2">
                        <select className={selectClass} value={fromMonth} onChange={(e) => setFromMonth(Number(e.target.value))} aria-label={t('dashboardMetrics.fromMonthYear')}>
                            {MONTH_OPTIONS.map((month) => <option key={month} value={month}>{String(month).padStart(2, '0')}</option>)}
                        </select>
                        <select className={selectClass} value={fromYear} onChange={(e) => setFromYear(Number(e.target.value))} aria-label={t('dashboardMetrics.fromYear')}>
                            {YEAR_OPTIONS.map((year) => <option key={year} value={year}>{year}</option>)}
                        </select>
                    </span>
                </label>
                <label className="flex flex-col gap-1 text-xs font-medium text-gray-600">
                    {t('dashboardMetrics.toMonthYear')}
                    <span className="flex gap-2">
                        <select className={selectClass} value={toMonth} onChange={(e) => setToMonth(Number(e.target.value))} aria-label={t('dashboardMetrics.toMonthYear')}>
                            {MONTH_OPTIONS.map((month) => <option key={month} value={month}>{String(month).padStart(2, '0')}</option>)}
                        </select>
                        <select className={selectClass} value={toYear} onChange={(e) => setToYear(Number(e.target.value))} aria-label={t('dashboardMetrics.toYear')}>
                            {YEAR_OPTIONS.map((year) => <option key={year} value={year}>{year}</option>)}
                        </select>
                    </span>
                </label>
                <button type="button" onClick={apply} disabled={!valid || loading} className="min-h-10 rounded-lg bg-red-600 px-4 text-sm font-semibold text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50">
                    {t('dashboardMetrics.applyFilter')}
                </button>
                {!valid && <span className="text-sm text-red-600">{t('dashboardMetrics.invalidMonthRange')}</span>}
            </div>

            {loading ? <TableLoading /> : rows.length ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-red-600 text-white">
                            <tr>
                                {sortHeader('stt', t('dashboardMetrics.dishNumber'))}
                                {sortHeader('dish', t('dashboardMetrics.dishName'))}
                                {sortHeader('quantity', t('dashboardMetrics.servings'), 'right')}
                                {sortHeader('rating_count', t('dashboardMetrics.reviewCount'), 'right')}
                                {sortHeader('avg_rating', t('dashboardMetrics.averageRating'), 'right')}
                                {sortHeader('gross_profit', t('dashboardMetrics.grossProfit'), 'right')}
                            </tr>
                        </thead>
                        <tbody>
                            {sortRows.map((row) => (
                                <tr key={row.dish_id} className="border-b hover:bg-gray-50">
                                    <td className="px-3 py-2">{sttByDishId.get(row.dish_id)}</td>
                                    <td className="px-3 py-2 font-semibold">{translateDishName(row)}</td>
                                    <td className="px-3 py-2 text-right">{nf(row.quantity)}</td>
                                    <td className="px-3 py-2 text-right">{nf(row.rating_count)}</td>
                                    <td className="px-3 py-2 text-right">{row.rating_count ? Number(row.avg_rating).toFixed(2) : '—'}</td>
                                    <td className="px-3 py-2 text-right font-semibold">{fmtMoney(row.gross_profit)}</td>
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

export default DishRankingSection;
