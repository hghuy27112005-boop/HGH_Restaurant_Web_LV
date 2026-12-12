import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    BarChart, Bar, CartesianGrid, XAxis, YAxis, Tooltip, Legend, ResponsiveContainer,
} from 'recharts';
import { adminAPI } from '../../../services/api';
import { ErrorMessage, TableLoading } from '../../../components/Shared';
import { MONTH_OPTIONS, YEAR_OPTIONS, fmtMoney, extractError } from './helpers';
import './grossProfitWaterfall.css';

const COST_COLOR = '#d97706';
const REVENUE_COLOR = '#16a34a';
const PROFIT_COLOR = '#2563eb';
const CURRENT_YEAR = new Date().getFullYear();
const CURRENT_MONTH = new Date().getMonth() + 1;

const monthLabel = (month, year) => `${String(month).padStart(2, '0')}/${year}`;

const ChartTooltip = ({ active, payload, t }) => {
    const row = payload?.[0]?.payload;
    if (!active || !row) return null;
    return (
        <div className="gross-profit-waterfall-tooltip rounded-lg border border-gray-200 bg-white p-3 text-sm shadow-lg">
            <p className="mb-2 font-semibold">{row.label}</p>
            {[
                [t('dashboardMetrics.ingredientCost'), row.ingredient_cost, COST_COLOR],
                [t('dashboardMetrics.revenue'), row.revenue, REVENUE_COLOR],
                [t('dashboardMetrics.grossProfit'), row.gross_profit, PROFIT_COLOR],
            ].map(([label, value, color]) => (
                <div key={label} className="flex items-center justify-between gap-5 py-0.5">
                    <span className="flex items-center gap-2"><i className="h-2.5 w-2.5 rounded-sm" style={{ backgroundColor: color }} />{label}</span>
                    <strong>{fmtMoney(value)}</strong>
                </div>
            ))}
        </div>
    );
};

const ChartLegend = ({ t }) => (
    <div className="flex flex-wrap justify-center gap-x-5 gap-y-2 pt-2 text-sm">
        {[
            [t('dashboardMetrics.ingredientCost'), COST_COLOR],
            [t('dashboardMetrics.revenue'), REVENUE_COLOR],
            [t('dashboardMetrics.grossProfit'), PROFIT_COLOR],
        ].map(([label, color]) => (
            <span key={label} className="inline-flex items-center gap-2"><i className="h-2.5 w-2.5 rounded-sm" style={{ backgroundColor: color }} />{label}</span>
        ))}
    </div>
);

const GrossProfitWaterfallSection = () => {
    const { t, i18n } = useTranslation();
    const english = i18n.resolvedLanguage?.startsWith('en');
    const [fromYear, setFromYear] = useState(CURRENT_YEAR);
    const [fromMonth, setFromMonth] = useState(1);
    const [toYear, setToYear] = useState(CURRENT_YEAR);
    const [toMonth, setToMonth] = useState(CURRENT_MONTH);
    const [applied, setApplied] = useState({ fromYear: CURRENT_YEAR, fromMonth: 1, toYear: CURRENT_YEAR, toMonth: CURRENT_MONTH });
    const [rows, setRows] = useState([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    const valid = fromYear * 12 + fromMonth <= toYear * 12 + toMonth;

    useEffect(() => {
        let cancelled = false;
        (async () => {
            try {
                setError(null);
                setLoading(true);
                const response = await adminAPI.dashboard.grossProfitMonthly({
                    from_year: applied.fromYear,
                    from_month: applied.fromMonth,
                    to_year: applied.toYear,
                    to_month: applied.toMonth,
                });
                if (!cancelled) {
                    setRows((response?.data?.data || []).map((row) => ({
                        ...row,
                        label: monthLabel(row.month, row.year),
                    })));
                }
            } catch (err) {
                if (!cancelled) {
                    setError(extractError(err, t('dashboardMetrics.chartLoadFailed')));
                    setRows([]);
                }
            } finally {
                if (!cancelled) setLoading(false);
            }
        })();
        return () => { cancelled = true; };
    }, [applied, t]);

    const selectClass = 'gross-profit-waterfall-select min-h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-800';
    const labelClass = 'flex min-w-0 flex-col gap-1 text-xs font-medium text-gray-600';
    const apply = () => valid && setApplied({ fromYear, fromMonth, toYear, toMonth });

    return (
        <div>
            {error && <ErrorMessage message={error} onClose={() => setError(null)} />}
            <div className="mb-4 flex flex-wrap items-end gap-3">
                <label className={labelClass}>
                    {t('dashboardMetrics.fromMonthYear')}
                    <span className="flex gap-2">
                        <select aria-label={t('dashboardMetrics.fromMonthYear')} className={selectClass} value={fromMonth} onChange={(e) => setFromMonth(Number(e.target.value))}>
                            {MONTH_OPTIONS.map((month) => <option key={month} value={month}>{String(month).padStart(2, '0')}</option>)}
                        </select>
                        <select aria-label={t('dashboardMetrics.fromYear')} className={selectClass} value={fromYear} onChange={(e) => setFromYear(Number(e.target.value))}>
                            {YEAR_OPTIONS.map((year) => <option key={year} value={year}>{year}</option>)}
                        </select>
                    </span>
                </label>
                <label className={labelClass}>
                    {t('dashboardMetrics.toMonthYear')}
                    <span className="flex gap-2">
                        <select aria-label={t('dashboardMetrics.toMonthYear')} className={selectClass} value={toMonth} onChange={(e) => setToMonth(Number(e.target.value))}>
                            {MONTH_OPTIONS.map((month) => <option key={month} value={month}>{String(month).padStart(2, '0')}</option>)}
                        </select>
                        <select aria-label={t('dashboardMetrics.toYear')} className={selectClass} value={toYear} onChange={(e) => setToYear(Number(e.target.value))}>
                            {YEAR_OPTIONS.map((year) => <option key={year} value={year}>{year}</option>)}
                        </select>
                    </span>
                </label>
                <button type="button" onClick={apply} disabled={!valid || loading} className="min-h-10 rounded-lg bg-red-600 px-4 text-sm font-semibold text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50">
                    {t('dashboardMetrics.createChart')}
                </button>
                {!valid && <span className="text-sm text-red-600">{t('dashboardMetrics.invalidMonthRange')}</span>}
            </div>

            <p className="mb-1 text-xs font-medium text-gray-600">{t('dashboardMetrics.waterfallUnit')}</p>
            <div className="h-[360px] min-w-0 w-full sm:h-[420px]">
                {loading ? <TableLoading /> : rows.length ? (
                    <ResponsiveContainer width="100%" height="100%">
                        <BarChart data={rows} margin={{ top: 8, right: 12, bottom: rows.length > 12 ? 28 : 8, left: 4 }} barGap={3}>
                            <CartesianGrid strokeDasharray="3 3" />
                            <XAxis dataKey="label" stroke="#dc2626" interval={0} angle={rows.length > 12 ? -35 : 0} textAnchor={rows.length > 12 ? 'end' : 'middle'} height={rows.length > 12 ? 58 : 30} tick={{ fontSize: 12 }} />
                            <YAxis stroke="#dc2626" width={54} allowDecimals tickFormatter={(value) => (Number(value) / 1_000_000).toLocaleString(english ? 'en-US' : 'vi-VN', { maximumFractionDigits: 1 })} />
                            <Tooltip content={<ChartTooltip t={t} />} />
                            <Legend content={<ChartLegend t={t} />} />
                            <Bar dataKey="ingredient_cost" name={t('dashboardMetrics.ingredientCost')} fill={COST_COLOR} radius={[4, 4, 0, 0]} maxBarSize={34} />
                            <Bar dataKey="revenue" name={t('dashboardMetrics.revenue')} fill={REVENUE_COLOR} radius={[4, 4, 0, 0]} maxBarSize={34} />
                            <Bar dataKey="gross_profit" name={t('dashboardMetrics.grossProfit')} fill={PROFIT_COLOR} radius={[4, 4, 0, 0]} maxBarSize={34} />
                        </BarChart>
                    </ResponsiveContainer>
                ) : (
                    <div className="flex h-full items-center justify-center text-gray-500">{t('dashboardMetrics.noData')}</div>
                )}
            </div>
        </div>
    );
};

export default GrossProfitWaterfallSection;
