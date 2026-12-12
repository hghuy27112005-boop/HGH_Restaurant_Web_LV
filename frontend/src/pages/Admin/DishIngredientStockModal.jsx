import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Modal } from '../../components/Shared';
import api from '../../services/api';
import { translateDishName } from '../../dishTranslations';
import { displayName, inventoryIngredientStatus, nextInventorySort, compareInventoryRows } from './inventoryUtils';
import './inventory.css';

const columns = ['ingredientCode', 'ingredientColumn', 'statusColumn', 'unitColumn', 'onHand', 'held', 'available'];
const sortable = ['ingredientCode', 'onHand', 'held', 'available'];

export default function DishIngredientStockModal({ dish, onClose }) {
    const { t, i18n } = useTranslation();
    const [rows, setRows] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [sort, setSort] = useState({ field: 'ingredientCode', direction: 'asc' });
    const english = i18n.resolvedLanguage?.startsWith('en');
    useEffect(() => {
        if (!dish) return;
        const controller = new AbortController();
        let active = true;
        setRows([]);
        setLoading(true);
        setError('');
        setSort({ field: 'ingredientCode', direction: 'asc' });
        api.get(`/admin/dishes/${dish.dish_id}/ingredient-stock`, { signal: controller.signal })
            .then(({ data }) => { if (active) setRows(data.data); })
            .catch(() => { if (active) setError('adminDish.stockLoadFailed'); })
            .finally(() => { if (active) setLoading(false); });
        return () => { active = false; controller.abort(); };
    }, [dish?.dish_id]);
    const number = value => Number(value || 0).toLocaleString(english ? 'en-US' : 'vi-VN', { maximumFractionDigits: 3 });
    return <Modal isOpen={Boolean(dish)} title={`${t('adminDish.stockModalTitle')}${dish ? ` — ${translateDishName(dish)}` : ''}`} onClose={onClose} cancelText={t('adminDish.btnClose')} showHeaderClose className="dish-stock-modal max-w-6xl">
        <div className="inventory-workspace">
            {loading ? <p role="status">{t('inventory.loading')}</p> : error ? <p role="alert" className="text-red-700 dark:text-red-300">{t(error)}</p> : <div className="max-w-full overflow-x-auto rounded-lg border border-gray-200">
                <table className="inventory-dish-stock-table">
                    <colgroup>{[17, 24, 17, 10, 11, 10, 11].map((width, index) => <col key={index} style={{ width: `${width}%` }} />)}</colgroup>
                    <thead><tr>{columns.map(key => <th key={key} scope="col" aria-sort={sortable.includes(key) ? (sort.field === key ? (sort.direction === 'desc' ? 'descending' : 'ascending') : 'none') : undefined}>
                        {sortable.includes(key) ? <button type="button" className="inventory-sort-button" onClick={() => setSort(previous => nextInventorySort(previous, key))}>{t(`inventory.${key}`)}<span aria-hidden="true">↕</span></button> : t(`inventory.${key}`)}
                    </th>)}</tr></thead>
                    <tbody>{[...rows].sort((a, b) => compareInventoryRows(a, b, sort)).map(row => <tr key={row.ingredient_id}>
                        <td>{row.ingredient_code}</td>
                        <td><strong>{displayName(english ? row.ingredient_name_en : row.ingredient_name_vi) || '—'}</strong></td>
                        <td><span className={`inventory-status inventory-status-${inventoryIngredientStatus(row)}`}>{t(`inventory.${inventoryIngredientStatus(row)}`)}</span></td>
                        <td>{row.unit_code || '—'}</td>
                        <td>{number(row.on_hand)} {row.unit_code}</td>
                        <td>{number(row.reserved)} {row.unit_code}</td>
                        <td><strong>{number(row.available)} {row.unit_code}</strong></td>
                    </tr>)}{!rows.length && <tr><td colSpan={7}>{t('adminDish.stockIngredientsEmpty')}</td></tr>}</tbody>
                </table>
            </div>}
        </div>
    </Modal>;
}
