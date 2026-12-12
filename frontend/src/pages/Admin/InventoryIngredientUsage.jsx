import React from 'react';
import {useTranslation} from 'react-i18next';
import {displayName, displayDecimal, localizedInventoryText} from './inventoryUtils';

export default function InventoryIngredientUsage({groups, type, onTypeChange, loading}) {
    const {t, i18n} = useTranslation();
    const tr = key => t(`inventory.${key}`);
    const en = i18n.resolvedLanguage?.startsWith('en');
    const name = item => displayName(en ? item.name_en : item.name_vi) || tr('usageUnlinkedDish');
    const labels = type === 'consumed' ? ['usageStockBefore','usageConsumed','usageStockAfter'] : type === 'held' ? ['usageAvailableBeforeHold','usageHeld','usageAvailableAfterHold'] : ['usageAvailableBeforeRelease','usageReleased','usageAvailableAfterRelease'];
    const number = (value, unit) => value == null ? tr('usageMissingSnapshot') : `${displayDecimal(value)} ${unit}`;
    return <section className="space-y-4">
        <div className="inventory-usage-filter"><label htmlFor="inventory-usage-type">{tr('movementType')}</label><select id="inventory-usage-type" value={type} onChange={event => onTypeChange(event.target.value)}>{['consumed','held','released'].map(value => <option key={value} value={value}>{tr(`usageType_${value}`)}</option>)}</select></div>
        <p>{tr('usageBalanceNote')}</p>
        {groups.map(group => <article className="inventory-panel inventory-usage-panel" key={group.key}>
            <div className="inventory-usage-heading"><h3><strong>{name(group)}</strong>{group.servings != null && <span> · {t('inventory.usageServings', {count: group.servings})}</span>}</h3><p>{tr('order')}: {group.order_id} · {tr('movementDate')}: {group.event_at_display || '—'}</p><span className="inventory-status">{tr(`usageType_${type}`)}</span></div>
            {type === 'released' && group.reason && <p className="inventory-usage-reason">{tr('reason')}: {t(`inventory.usageReason_${group.reason}`, {defaultValue: localizedInventoryText(group.reason, en)})}</p>}
            <div className="inventory-usage-scroll"><table className="inventory-usage-table"><thead><tr><th scope="col">{name(group)}</th>{group.ingredients.map(ingredient => <th scope="col" key={ingredient.ingredient_id}>{name(ingredient)} ({ingredient.unit})</th>)}</tr></thead><tbody>{labels.map((label, index) => <tr key={label}><th scope="row">{tr(label)}</th>{group.ingredients.map(ingredient => <td key={ingredient.ingredient_id}>{number(ingredient[index === 0 ? 'before' : index === 1 ? 'quantity' : 'after'], ingredient.unit)}</td>)}</tr>)}</tbody></table></div>
            <details className="inventory-usage-lots"><summary>{tr('usageViewLots')}</summary>{group.ingredients.map(ingredient => <div key={ingredient.ingredient_id}><strong>{name(ingredient)}</strong>{ingredient.lots.map((lot, index) => <p key={index}>{lot.code || '—'} · {number(lot.quantity, ingredient.unit)}</p>)}</div>)}</details>
        </article>)}
        {!loading && !groups.length && <p>{tr('empty')}</p>}
    </section>;
}
