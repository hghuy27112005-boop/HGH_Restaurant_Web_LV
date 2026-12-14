import React, {useEffect, useState} from 'react';
import {useTranslation} from 'react-i18next';
import api from '../../services/api';
import {budgetThousandsCeil} from './dishBudgetFormat';

export default function DishBudgetRow({rows, quantities, pricing}) {
    const {t,i18n} = useTranslation();
    const [result,setResult] = useState(null);
    const positive = value => value == null || value === '' || !Number.isFinite(Number(value)) || Number(value) <= 0 ? null : value;
    const payload = JSON.stringify({pricing,ingredients:rows.map((row,index) => ({ingredient_id:row.ingredient_id || null,
        name_vi:row.name_vi || row.ingredient_name_vi || '',name_en:row.name_en || row.ingredient_name || '',
        quantity_category:row.quantity_category || 'other',quantities:{unit:row.quantity_unit || null,
            ...Object.fromEntries(['low','standard','high'].map(tier => [tier,positive(quantities?.[row._quantityKey ?? row.ingredient_id ?? `draft-${index}`]?.[tier])]))}}))});
    useEffect(() => {
        const controller = new AbortController();
        const timer = setTimeout(() => {
            if (!rows.length) {setResult({source:payload,tiers:{}}); return;}
            api.post('/admin/dishes/recipe-budget',JSON.parse(payload),{signal:controller.signal})
                .then(({data}) => {if (!controller.signal.aborted) setResult({source:payload,tiers:data.tiers});})
                .catch(() => {if (!controller.signal.aborted) setResult({source:payload,tiers:{}});});
        },350);
        return () => {clearTimeout(timer);controller.abort();};
    },[payload]);
    const current = result?.source === payload;
    const english = i18n.resolvedLanguage?.startsWith('en');
    return <tr className="border-t font-semibold bg-gray-50 text-gray-900 dark:bg-gray-800 dark:text-gray-100">
        <th scope="row" className="p-2 text-left">{t('adminDish.budgetUsed')}</th>
        {['low','standard','high'].map(tier => {
            const row = current ? result.tiers[tier] : null;
            const used = row?.status !== 'incomplete' ? budgetThousandsCeil(row?.evaluated_cost_precise ?? row?.evaluated_cost,english) : null;
            const allowed = budgetThousandsCeil(row?.budget_precise ?? row?.budget,english);
            return <td key={tier} className={`p-2 text-center whitespace-nowrap ${row?.status === 'exceeded' ? 'text-red-600 dark:text-red-400' : ''}`} aria-live="polite">{!current ? '…' : used === null || allowed === null ? t('recipeBudget.incomplete') : `${used}/${allowed}k`}</td>;
        })}
    </tr>;
}
