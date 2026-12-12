import React, {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {ResponsiveContainer, BarChart, Bar, CartesianGrid, XAxis, YAxis, Tooltip, Legend} from 'recharts';
import {RED} from './DashboardSections/helpers';
import api from '../../services/api';
import InventoryErrorModal from './InventoryErrorModal';
import InventoryDishReport from './InventoryDishReport';
import {StatGrid, StatCard} from '../../components/AdminUI';
import {IngredientSearch} from './InventorySearch';
import {DateFilter, dateFilterToParams, formatDmy} from './Orders/orderTools';
import {displayDecimal, displayName, ingredientCodeMatches, inventoryMoney} from './inventoryUtils';

const recentDates = () => ({mode: 'day', month: '', dates: Array.from({length: 30}, (_, index) => {
    const day = new Date(); day.setDate(day.getDate() - index); return formatDmy(day);
})});

export default function InventoryReport() {
    const {t, i18n} = useTranslation();
    const tr = key => t(`inventory.${key}`);
    const en = i18n.resolvedLanguage?.startsWith('en');
    const [ingredient, setIngredient] = useState(null);
    const [channel, setChannel] = useState('');
    const [dates, setDates] = useState(recentDates);
    const [data, setData] = useState(null);
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(false);
    const requestId = useRef(0);
    useEffect(() => {
        const id = ++requestId.current;
        const controller = new AbortController();
        setLoading(true);
        api.get('/admin/stocks/reports', {params: {calendar: true, dish_grouped: true, ...dateFilterToParams(dates)}, signal: controller.signal})
            .then(response => {if (id === requestId.current) setData(response.data);})
            .catch(error => {if (id === requestId.current && !controller.signal.aborted) setError(error.response?.data?.message || tr('failed'));})
            .finally(() => {if (id === requestId.current) setLoading(false);});
        return () => {requestId.current++; controller.abort();};
    }, [dates]);
    const allRows = data?.data || [];
    const rows = allRows.filter(row => !ingredient || ingredient.includes(String(row.ingredient_id)));
    const searchRows = allRows.map(row => ({...row, ingredient_name_vi: row.name_vi, ingredient_name_en: row.name_en}));
    const showQuantity = ingredient !== null && rows.length === 1;
    const days = {};
    rows.forEach(row => row.days.forEach(day => {
        days[day.date] ??= {date: day.date, receipt_value: 0, issue_value: 0, consumption_quantity: 0};
        days[day.date].receipt_value += Number(day.receipt_value);
        days[day.date].issue_value += Number(day.issue_value);
        days[day.date].consumption_quantity += Number(day.consumption_quantity);
    }));
    const money = value => value === null ? tr('unknownCost') : inventoryMoney(value, en);
    const name = row => displayName(en ? row.name_en : row.name_vi);
    const ticks = new Intl.NumberFormat(en ? 'en-US' : 'vi-VN', {maximumFractionDigits: 2});
    const selectedDates = data?.selected_dates || [];
    const hasGaps = selectedDates.length > 1 && (new Date(selectedDates.at(-1) + 'T12:00:00') - new Date(selectedDates[0] + 'T12:00:00')) / 86400000 + 1 > selectedDates.length;
    return <section className="inventory-workspace inventory-report space-y-4">
        <div className="inventory-history-calendar"><DateFilter label={t('inventory.historyDate')} value={dates} onChange={setDates} daysOnly /></div>
        {loading && <p role="status">{tr('loading')}</p>}
        {hasGaps && <p>{tr('reportDisjointDates')}</p>}
        <InventoryErrorModal error={error} onClose={() => setError('')} />
        <div className="inventory-report-stats"><StatGrid>{[['lowStock', rows.filter(row => row.low_stock).length, 'fa-box-open', 'orange'], ['expiring', rows.reduce((sum, row) => sum + row.expiring_lots, 0), 'fa-hourglass-half', 'yellow'], ['mismatch', rows.filter(row => !row.reconciled).length, 'fa-scale-balanced', 'purple'], ['closing_value', rows.some(row => row.closing_value === null) ? null : rows.reduce((sum, row) => sum + Number(row.closing_value), 0), 'fa-sack-dollar', 'green']].map(([key, value, icon, tone]) => <StatCard key={key} label={<span>{tr(key)}</span>} value={key === 'closing_value' ? money(value) : displayDecimal(value)} icon={icon} tone={tone} />)}</StatGrid></div>
        <IngredientSearch rows={searchRows} onApply={({mode, value}) => setIngredient(searchRows.filter(row => mode === 'code' ? ingredientCodeMatches(row.ingredient_code, value) : name(row).toLocaleLowerCase().includes(value.toLocaleLowerCase())).map(row => String(row.ingredient_id)))} onReset={() => setIngredient(null)} />
        <div className="inventory-report-order-type"><label htmlFor="inventory-report-order-type">{tr('channel')}</label><select id="inventory-report-order-type" value={channel} onChange={event => setChannel(event.target.value)}><option value="">{tr('all')}</option>{['booking_table','delivery'].map(value => <option key={value} value={value}>{tr(value)}</option>)}</select></div>
        <section className="inventory-report-chart-panel" aria-labelledby="inventory-report-chart-title">
        <h3 id="inventory-report-chart-title" className="inventory-report-chart-title">{tr('reportTrend')}</h3>
        <div className="inventory-report-chart"><p className="inventory-report-axis-unit">{tr('thousandCurrency')}</p><div className="inventory-report-chart-canvas"><ResponsiveContainer width="100%" height="100%"><BarChart data={Object.values(days).sort((a,b) => a.date.localeCompare(b.date))} maxBarSize={18} barGap={4} margin={{top: 12, right: 24, left: 8, bottom: 8}}>
            <CartesianGrid strokeDasharray="3 3" />
            <XAxis dataKey="date" stroke={RED} tickFormatter={value => value.slice(8,10) + '/' + value.slice(5,7)} minTickGap={18} />
            <YAxis stroke={RED} width={78} tickMargin={6} tickFormatter={value => ticks.format(value / 1000)} />
            <Tooltip labelFormatter={value => value.slice(8,10) + '/' + value.slice(5,7) + '/' + value.slice(0,4)} formatter={(value, label, item) => [item.dataKey === 'consumption_quantity' ? `${displayDecimal(Number(Number(value).toFixed(3)))} ${rows[0]?.unit || ''}` : inventoryMoney(Number(value).toFixed(2), en), label]} />
            <Legend />
            <Bar dataKey="receipt_value" name={tr('receipts')} fill="#16a34a" />
            <Bar dataKey="issue_value" name={tr('issues')} fill="#dc2626" />
            {showQuantity && <Bar dataKey="consumption_quantity" name={`${tr('consumption')} (${rows[0]?.unit || ''})`} fill="#2563eb" yAxisId="quantity" />}
            {showQuantity && <YAxis stroke={RED} yAxisId="quantity" orientation="right" width={60} />}
        </BarChart></ResponsiveContainer></div></div>
        </section>
        <div className="inventory-catalog-scroll inventory-report-scroll"><table className="inventory-catalog-table inventory-report-table"><colgroup>{['160px','180px','95px','95px','95px','115px','95px','215px','130px'].map((width,index) => <col key={index} style={{width}} />)}</colgroup><thead><tr><th>{tr('ingredientCode')}</th><th>{tr('ingredientColumn')}</th>{['opening','receipts','issues','adjustments','closing','closing_value'].map(key => <th key={key}>{tr(key)}</th>)}<th>{tr('details')}</th></tr></thead><tbody>{rows.map(row => <tr key={row.ingredient_id}><td>{row.ingredient_code}</td><td><strong>{name(row)}</strong> ({row.unit || '—'})</td>{['opening','receipts','issues','adjustments','closing','closing_value'].map(key => <td key={key}>{key === 'closing_value' ? money(row[key]) : `${displayDecimal(row[key])} ${row.unit || ''}`}</td>)}<td><span className="inventory-status">{tr(row.reconciled ? 'correct' : 'mismatch')}</span>{row.low_stock && <small className="block">{tr('lowStock')}</small>}{Number(row.unselected_change) !== 0 && <small className="block">{tr('reportGapChange')}: {displayDecimal(row.unselected_change)} {row.unit}</small>}</td></tr>)}{!loading && !rows.length && <tr><td colSpan={9}>{tr('empty')}</td></tr>}</tbody></table></div>
        <InventoryDishReport key={JSON.stringify([dates,channel,ingredient])} dates={dates} channel={channel} ingredient={ingredient} />
    </section>;
}
