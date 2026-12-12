import React, {useEffect, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {Modal} from '../../components/Shared';
import {displayName, displayDecimal, inventoryMoney, localizedInventoryText} from './inventoryUtils';

export default function InventoryMovementGroups({groups, loading}) {
    const {t, i18n} = useTranslation();
    const tr = key => t(`inventory.${key}`);
    const en = i18n.resolvedLanguage?.startsWith('en');
    const [selected, setSelected] = useState(null);
    const [dishId, setDishId] = useState(null);
    useEffect(() => {setSelected(null); setDishId(null);}, [groups]);
    const name = value => displayName(en ? value.name_en : value.name_vi) || '—';
    const reason = value => ['waste_damage','waste_expired','internal_use','supplier_return'].includes(value) ? tr(value) : value === 'Received purchase' ? tr('receipt') : value === 'Order cooking started' ? tr('consumption') : localizedInventoryText(value, en) || '—';
    const reference = group => [group.document_code, group.order_id && `${tr('order')}: ${group.order_id}`].filter(Boolean).join(' · ') || group.reference_code || '—';
    const lineTable = lines => <div className="inventory-detail-scroll"><table className="inventory-detail-table inventory-movement-lines"><thead><tr>{['ingredientCode','ingredientColumn','batch','movementChange','before','after','stockPrice','amountColumn'].map(key => <th key={key}>{tr(key)}</th>)}</tr></thead><tbody>
        {lines.map(line => <tr key={line.transaction_id}><td>{line.ingredient_code || '—'}</td><td>{name(line)}</td><td>{line.batch_code || '—'}</td><td>{line.direction === 'increase' ? '+' : '−'}{displayDecimal(line.quantity)} {line.unit_code}</td><td>{displayDecimal(line.quantity_before)} {line.unit_code}</td><td>{displayDecimal(line.quantity_after)} {line.unit_code}</td><td>{line.unit_price == null ? '—' : inventoryMoney(line.unit_price, en, line.unit_code)}</td><td>{line.amount == null ? '—' : inventoryMoney(line.amount, en)}</td></tr>)}
        {!lines.length && <tr><td colSpan={8}>{tr('empty')}</td></tr>}
    </tbody></table></div>;
    const dish = selected?.dishes?.find(item => item.order_item_id === dishId);
    return <>
        <div className="inventory-catalog-scroll"><table className="inventory-documents-table inventory-movement-table"><thead><tr>{['movementDate','movementType','movementReference','movementContent','ingredientCount','actionsColumn'].map(key => <th key={key}>{tr(key)}</th>)}</tr></thead><tbody>
            {groups.map(group => <tr key={group.group_key}><td>{group.created_at_display || '—'}</td><td><span className="inventory-status">{tr(group.type)}</span></td><td><div className="inventory-movement-reference">{group.document_code && <span>{group.document_code}</span>}{group.order_id && <span>{tr('order')}: {group.order_id}</span>}{!group.document_code && !group.order_id && <span>{group.reference_code || '—'}</span>}</div></td><td><div className={`inventory-movement-content${group.type === 'consumption' && group.dishes.length > 2 ? ' has-more-dishes' : ''}`}><span className="inventory-movement-excerpt">{group.type === 'consumption' ? (group.dishes.length ? group.dishes.slice(0, 2).map(item => `${name(item)} × ${item.quantity}`).join(', ') : tr('unattributedIngredients')) : reason(group.reason)}</span>{group.type === 'consumption' && group.dishes.length > 2 && <span>{t('inventory.moreDishes', {count: group.dishes.length - 2})}</span>}</div></td><td>{group.ingredient_count}</td><td><div className="inventory-row-actions"><button type="button" onClick={() => {setSelected(group); setDishId(null);}}>{tr('details')}</button></div></td></tr>)}
            {!loading && !groups.length && <tr><td colSpan={6}>{tr('empty')}</td></tr>}
        </tbody></table></div>
        <Modal isOpen={!!selected} title={tr('movementDetails')} dialogLabel={tr('movementDetails')} className="max-w-6xl inventory-ingredient-modal" showHeaderClose cancelText={tr('close')} onClose={() => setSelected(null)}>
            {selected && <div className="inventory-workspace inventory-ingredient-detail">
                <p><strong>{tr(selected.type)}</strong> · {reference(selected)} · {selected.created_at_display}</p>
                {selected.original_document_code && <p>{tr('originalDocument')}: {selected.original_document_code}</p>}
                <p>{tr('reason')}: {reason(selected.reason)}</p>
                <p>{tr('movementDetailNote')}</p>
                {selected.type === 'consumption' && selected.dishes.length > 0 ? <>
                    <div className="inventory-catalog-scroll"><table className="inventory-documents-table inventory-dish-table"><thead><tr><th>{tr('dish')}</th><th>{tr('servings')}</th><th>{tr('actionsColumn')}</th></tr></thead><tbody>{selected.dishes.map(item => <tr key={item.order_item_id}><td>{name(item)}</td><td>{item.quantity}</td><td><div className="inventory-row-actions"><button type="button" aria-expanded={dishId === item.order_item_id} onClick={() => setDishId(dishId === item.order_item_id ? null : item.order_item_id)}>{tr('viewUsedIngredients')}</button></div></td></tr>)}</tbody></table></div>
                    {dish && <section className="space-y-3"><h3 className="font-bold">{name(dish)} × {dish.quantity}</h3>{lineTable(dish.lines)}</section>}
                    {selected.unattributed_lines.length > 0 && <section className="space-y-3"><h3 className="font-bold">{tr('unattributedIngredients')}</h3>{lineTable(selected.unattributed_lines)}</section>}
                </> : lineTable(selected.lines)}
            </div>}
        </Modal>
    </>;
}
