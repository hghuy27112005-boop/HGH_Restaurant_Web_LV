import React from 'react';
import InventoryMovementGroups from './InventoryMovementGroups';
import InventoryIngredientUsage from './InventoryIngredientUsage';
import {useTranslation} from 'react-i18next';
import {DateFilter} from './Orders/orderTools';

export default function InventoryHistory({dates, onDatesChange, active, onTabChange, movements, reservations, loading, usageType, onUsageTypeChange}) {
    const {t} = useTranslation();
    const tr = key => t(`inventory.${key}`);
    return <section className="space-y-4">
        <div className="inventory-history-calendar"><DateFilter label={t('inventory.historyDate')} value={dates} onChange={onDatesChange} daysOnly /></div>
        <div className="flex flex-wrap gap-2">{['movements','reservations'].map(value => <button key={value} type="button" aria-pressed={active === value} onClick={() => onTabChange(value)}>{tr(value)}</button>)}</div>
        {loading && <p role="status">{tr('loading')}</p>}
        {active === 'movements' ? <InventoryMovementGroups key={JSON.stringify(dates)} groups={movements} loading={loading} /> : <InventoryIngredientUsage groups={reservations} type={usageType} onTypeChange={onUsageTypeChange} loading={loading} />}
    </section>;
}
