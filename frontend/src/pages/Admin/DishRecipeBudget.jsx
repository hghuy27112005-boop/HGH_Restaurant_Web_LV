import React, {useEffect, useState} from 'react';
import {useTranslation} from 'react-i18next';
import api from '../../services/api';
import {formatCurrency} from '../../utils/formatCurrency';
import InventoryErrorModal from './InventoryErrorModal';

export default function DishRecipeBudget({rows, quantities, pricing}) {
    const {t,i18n} = useTranslation();
    const [report,setReport] = useState(null);
    const [loading,setLoading] = useState(false);
    const [error,setError] = useState('');
    const amount = value => value == null || value === '' || !Number.isFinite(Number(value)) || Number(value) <= 0 ? null : value;
    const payload = JSON.stringify({pricing,ingredients:rows.map((row,index) => ({ingredient_id:row.ingredient_id || null,
        name_vi:row.name_vi || row.ingredient_name_vi || '', name_en:row.name_en || row.ingredient_name || '',
        quantity_category:row.quantity_category || 'other',quantities:{unit:row.quantity_unit || null,
            ...Object.fromEntries(['low','standard','high'].map(tier => [tier,amount(quantities?.[row._quantityKey ?? row.ingredient_id ?? `draft-${index}`]?.[tier])]))}}))});
    useEffect(() => {
        if (!rows.length) {setReport(null); return;}
        const controller = new AbortController();
        setLoading(true);
        const timer = setTimeout(() => {
            api.post('/admin/dishes/recipe-budget',JSON.parse(payload),{signal:controller.signal}).then(({data}) => {if (!controller.signal.aborted) setReport(data);})
                .catch(error => {if (!controller.signal.aborted) {setReport(null); setError(Object.values(error.response?.data?.errors || {}).flat().join('\n') || t('inventory.failed'));}})
                .finally(() => {if (!controller.signal.aborted) setLoading(false);});
        },400);
        return () => {clearTimeout(timer); controller.abort();};
    },[payload]);
    const tr = key => t(`recipeBudget.${key}`);
    const money = value => value === null ? tr('unknown') : formatCurrency(value);
    const name = row => i18n.resolvedLanguage?.startsWith('en') ? row.name_en : row.name_vi;
    if (!rows.length) return null;
    return <section className="rounded-lg border border-gray-200 bg-white p-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 space-y-3">
        <h3 className="font-semibold">{tr('title')}</h3><p className="text-sm">{tr('help')}</p>
        {loading ? <p role="status">{t('inventory.loading')}</p> : report && <>
            <div className="overflow-x-auto"><table className="min-w-full text-sm"><thead><tr>{['tier','price','cost','budget','excess','status'].map(key => <th className="p-2 text-center whitespace-nowrap" key={key}>{tr(key)}</th>)}</tr></thead><tbody>{Object.entries(report.tiers).map(([tier,row]) => <tr key={tier} className="border-t"><td className="p-2">{tr(tier)}</td><td className="p-2 text-center">{money(row.price)}</td><td className="p-2 text-center">{row.missing.length ? tr('unknown') : money(row.evaluated_cost)}</td><td className="p-2 text-center">{money(row.budget)}</td><td className="p-2 text-center">{row.status === 'incomplete' ? tr('unknown') : money(row.over_budget)}</td><td className={`p-2 text-center font-semibold ${row.status === 'exceeded' ? 'text-red-600 dark:text-red-400' : ''}`}>{tr(row.status)}</td></tr>)}</tbody></table></div>
            {Object.values(report.tiers).some(row => row.status === 'exceeded') && <p role="status" className="font-medium text-red-600 dark:text-red-400">{tr('overHelp')}</p>}
            {Object.values(report.tiers).some(row => row.status === 'incomplete') && <p role="status">{tr('missingHelp')}</p>}
            <details><summary className="cursor-pointer font-medium">{tr('details')}</summary><div className="overflow-x-auto mt-2"><table className="min-w-full text-sm"><thead><tr><th className="p-2 text-left">{t('inventory.ingredientColumn')}</th><th className="p-2">{tr('unitCost')}</th>{['low','standard','high'].map(tier => <th key={tier} className="p-2">{tr(tier)}</th>)}</tr></thead><tbody>{report.ingredients.map((row,index) => <tr key={index} className="border-t"><td className="p-2">{name(row)}</td><td className="p-2 text-center">{row.cost_per_unit === null ? tr('unknown') : `${money(row.cost_per_unit)}/${row.unit}`}</td>{['low','standard','high'].map(tier => <td className="p-2 text-center whitespace-nowrap" key={tier}>{row.quantities[tier] ?? '—'} {row.unit} · {money(row.costs[tier])}</td>)}</tr>)}</tbody></table></div></details>
        </>}
        <InventoryErrorModal error={error} onClose={() => setError('')} />
    </section>;
}
