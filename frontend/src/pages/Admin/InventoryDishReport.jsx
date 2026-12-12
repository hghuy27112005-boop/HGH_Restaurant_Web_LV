import React, {useEffect, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {Modal} from '../../components/Shared';
import api from '../../services/api';
import {dateFilterToParams, Pagination} from './Orders/orderTools';
import InventoryErrorModal from './InventoryErrorModal';
import {displayDecimal, displayName, inventoryMoney} from './inventoryUtils';

export default function InventoryDishReport({dates, channel, ingredient}) {
    const {t, i18n} = useTranslation();
    const tr = key => t(`inventory.${key}`);
    const en = i18n.resolvedLanguage?.startsWith('en');
    const [page,setPage] = useState(1);
    const [summary,setSummary] = useState({data:[],last_page:1,total:0});
    const [loading,setLoading] = useState(true);
    const [error,setError] = useState('');
    const [dish,setDish] = useState(null);
    const [details,setDetails] = useState([]);
    const [detailLoading,setDetailLoading] = useState(false);
    const params = () => ({calendar:1,...dateFilterToParams(dates),channel:channel || undefined,ingredient_filter:ingredient !== null ? 1 : 0,ingredient_ids:ingredient || undefined});
    const fail = error => setError(Object.values(error.response?.data?.errors || {}).flat().join('\n') || error.response?.data?.message || tr('failed'));
    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        api.get('/admin/stocks/reports/dishes',{params:{...params(),page},signal:controller.signal})
            .then(response => {if (!controller.signal.aborted) setSummary(response.data);})
            .catch(error => {if (!controller.signal.aborted) fail(error);})
            .finally(() => {if (!controller.signal.aborted) setLoading(false);});
        return () => controller.abort();
    },[page,dates,channel,ingredient]);
    useEffect(() => {
        if (!dish) return;
        const controller = new AbortController();
        setDetails([]); setDetailLoading(true);
        api.get(`/admin/stocks/reports/dishes/${dish.dish_id}`,{params:params(),signal:controller.signal})
            .then(response => {if (!controller.signal.aborted) setDetails(response.data.data);})
            .catch(error => {if (!controller.signal.aborted) fail(error);})
            .finally(() => {if (!controller.signal.aborted) setDetailLoading(false);});
        return () => controller.abort();
    },[dish,dates,channel,ingredient]);
    const name = row => displayName(en ? row.name_en : row.name_vi);
    const money = value => value === null ? tr('unknownCost') : inventoryMoney(value,en);
    return <section className="space-y-3">
        <h3>{tr('dishUsage')}</h3>
        <p>{tr('reportNote')}</p>
        {ingredient !== null && <p>{tr('dishUsageFilteredNote')}</p>}
        {summary.unattributed_movements > 0 && <p>{t('inventory.dishUsageUnlinked', {count:summary.unattributed_movements})}</p>}
        {loading && <p role="status">{tr('loading')}</p>}
        <div className="inventory-catalog-scroll"><table className="inventory-report-usage-table inventory-dish-summary"><thead><tr>{['dish','cookedServings','dishCostTotal','actionsColumn'].map(key => <th key={key}>{tr(key)}</th>)}</tr></thead><tbody>
            {summary.data.map(row => <tr key={row.dish_id}><td><strong>{name(row)}</strong></td><td>{row.servings}</td><td>{money(row.cost_total)}</td><td><div className="inventory-row-actions"><button type="button" onClick={() => setDish(row)}>{tr('viewUsedIngredients')}</button></div></td></tr>)}
            {!loading && !summary.data.length && <tr><td colSpan={4}>{tr('empty')}</td></tr>}
        </tbody></table></div>
        <div className="inventory-report-pagination"><Pagination currentPage={page} lastPage={summary.last_page || 1} onChange={setPage} showSinglePage /></div>
        <Modal isOpen={!!dish} title={tr('dishIngredientDetails')} dialogLabel={tr('dishIngredientDetails')} className="max-w-4xl inventory-ingredient-modal" showHeaderClose cancelText={tr('close')} onClose={() => setDish(null)}>
            {dish && <div className="inventory-workspace inventory-ingredient-detail">
                <h3><strong>{name(dish)}</strong> · {t('inventory.usageServings',{count:dish.servings})}</h3>
                <p>{tr('dishCostTotal')}: {money(dish.cost_total)}</p>
                {ingredient !== null && <p>{tr('dishUsageFilteredNote')}</p>}
                {detailLoading && <p role="status">{tr('loading')}</p>}
                <div className="inventory-detail-scroll"><table className="inventory-report-usage-table inventory-dish-detail"><thead><tr>{['ingredientColumn','consumedQuantity','dishCostColumn'].map(key => <th key={key}>{tr(key)}</th>)}</tr></thead><tbody>{details.map(row => <tr key={row.ingredient_id}><td>{name(row)}</td><td>{displayDecimal(row.quantity)} {row.unit}</td><td>{money(row.cost_total)}</td></tr>)}{!detailLoading && !details.length && <tr><td colSpan={3}>{tr('empty')}</td></tr>}</tbody></table></div>
            </div>}
        </Modal>
        <InventoryErrorModal error={error} onClose={() => setError('')} />
    </section>;
}
