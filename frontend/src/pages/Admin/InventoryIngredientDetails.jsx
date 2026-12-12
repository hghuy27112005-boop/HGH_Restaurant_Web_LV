import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Modal } from '../../components/Shared';
import api from '../../services/api';
import { displayName, displayDecimal, inventoryMoney } from './inventoryUtils';

export default function InventoryIngredientDetails({ ingredient, onClose, onError, status }) {
    const {t, i18n} = useTranslation();
    const tr = key => t(`inventory.${key}`);
    const [data, setData] = useState(null);
    const [pages, setPages] = useState({receipts: 1, issues: 1});
    const [loading, setLoading] = useState(true);
    useEffect(() => {
        let active = true;
        setLoading(true);
        api.get(`/admin/stocks/ingredients/${ingredient.ingredient_id}/details`, {params: {receipts_page: pages.receipts, issues_page: pages.issues}})
            .then(response => { if (active) setData(response.data); })
            .catch(error => { if (active) onError(error); })
            .finally(() => { if (active) setLoading(false); });
        return () => { active = false; };
    }, [ingredient.ingredient_id, pages]);
    const en = i18n.resolvedLanguage?.startsWith('en');
    const number = value => value === null || value === undefined ? tr('unknownCost') : displayDecimal(value);
    const money = (value, unit = '') => value === null || value === undefined ? tr('unknownCost') : inventoryMoney(value, en, unit);
    const name = displayName(i18n.resolvedLanguage?.startsWith('en') ? ingredient.ingredient_name_en : ingredient.ingredient_name_vi);
    return <Modal isOpen title={tr('ingredientDetails')} dialogLabel={tr('ingredientDetails')} className="max-w-6xl inventory-ingredient-modal" showHeaderClose cancelText={tr('close')} onClose={onClose}>
        <div className="inventory-ingredient-detail">
            <article className="inventory-panel p-4 space-y-3"><h3><strong>{name}</strong> <small>{ingredient.ingredient_code}</small></h3><p>{tr(status)}</p>
                <div className="flex flex-wrap gap-4"><span>{tr('onHand')}: {number(ingredient.on_hand)} {ingredient.unit_code}</span><span>{tr('held')}: {number(ingredient.reserved)} {ingredient.unit_code}</span><strong>{tr('available')}: {number(ingredient.available)} {ingredient.unit_code}</strong></div>
                <details><summary>{tr('lots')} ({ingredient.lots.length})</summary>{ingredient.lots.map(lot => <p key={lot.inventory_lot_id}>{lot.batch_code || '—'} · {number(lot.quantity_remaining)} {ingredient.unit_code} · {lot.expiry_date || tr('unknownExpiry')}</p>)}</details>
            </article>
            <p className="inventory-form-note">{tr('ingredientMovementsNote')}</p>
            {loading && <p role="status">{tr('loading')}</p>}
            {['receipts', 'issues'].map(section => <section key={section} className="space-y-3"><h3 className="font-bold text-lg">{tr(section === 'receipts' ? 'receipt' : 'issue')}</h3>
                <div className="inventory-detail-scroll"><table className="inventory-detail-table"><thead><tr><th>{tr('movementDate')}</th><th>{tr('documentCode')}</th><th>{tr('batch')}</th><th>{tr('purchase_unit')}</th><th>{tr('priceColumn')} ({tr('currency')})</th><th>{tr(section === 'receipts' ? 'actualReceipt' : 'actualIssue')}</th><th>{tr('amountColumn')} ({tr('currency')})</th></tr></thead><tbody>
                    {data?.[section]?.data.map(entry => <tr key={entry.transaction_id}><td>{new Date(entry.date).toLocaleString(i18n.resolvedLanguage)}<small className="block">{tr(entry.type)}</small></td><td>{entry.document_code || '—'}</td><td>{entry.batch_code || '—'}</td><td>{tr(`units.${entry.unit}`, {defaultValue: entry.unit})}</td><td>{money(entry.unit_price, tr(`units.${entry.unit}`))}</td><td>{number(entry.quantity)}{tr(`units.${entry.unit}`)}</td><td>{money(entry.amount)}</td></tr>)}
                    {!loading && !data?.[section]?.data.length && <tr><td colSpan={7}>{tr('empty')}</td></tr>}
                </tbody></table></div>
                {(data?.[section]?.last_page || 1) > 1 && <div className="inventory-table-actions"><button type="button" disabled={loading || pages[section] === 1} onClick={() => setPages(previous => ({...previous, [section]: previous[section] - 1}))}>{tr('previous')}</button><span>{pages[section]} / {data[section].last_page}</span><button type="button" disabled={loading || pages[section] >= data[section].last_page} onClick={() => setPages(previous => ({...previous, [section]: previous[section] + 1}))}>{tr('next')}</button></div>}
            </section>)}
        </div>
    </Modal>;
}
