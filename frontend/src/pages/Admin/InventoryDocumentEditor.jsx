import React, { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Modal } from '../../components/Shared';
import api from '../../services/api';
import IngredientPicker from './IngredientPicker';
import { displayName, displayDecimal, inventoryMoney, lineAmount, sumAmounts } from './inventoryUtils';

export const emptyInventoryLine = () => ({ ingredient_id: '', quantity: '', document_quantity: '', unit_price: '', expiry_date: '' });

export default function InventoryDocumentEditor({ kind, lines, setLines, rows, reason, setReason, busy, onClose, onSave, onError }) {
    const { t, i18n } = useTranslation();
    const tr = key => t(`inventory.${key}`);
    const en = i18n.resolvedLanguage?.startsWith('en');
    const receipt = kind === 'receipt';
    const form = useRef(null);
    const [total, setTotal] = useState(null);
    const [preview, setPreview] = useState(null);
    const [calculating, setCalculating] = useState(false);
    const [selected, setSelected] = useState(0);
    const [lotCodes, setLotCodes] = useState([]);
    useEffect(() => {
        if (!receipt) return;
        let active = true;
        api.get('/admin/stocks/documents/lot-codes').then(({data}) => { if (active) setLotCodes(data.codes); }).catch(error => { if (active) onError(error.response?.data?.message || tr('failed')); });
        return () => { active = false; };
    }, [receipt]);
    useEffect(() => {
        setCalculating(false);
        if (receipt || lines.some(line => !line.ingredient_id)) return;
        let active = true;
        const timer = setTimeout(async () => {
            setCalculating(true);
            try {
                const {data} = await api.post('/admin/stocks/documents/preview', {reason: reason || 'internal_use', items: lines.map(line => ({ingredient_id: line.ingredient_id, quantity: Number(line.quantity) > 0 ? line.quantity : '0.001', quantity_basis: 'purchase'}))});
                if (active) setPreview(data.items);
            } catch (error) { if (active) onError(error.response?.data?.message || tr('failed')); }
            finally { if (active) setCalculating(false); }
        }, 250);
        return () => { active = false; clearTimeout(timer); };
    }, [receipt, lines, reason]);
    const eligible = rows.filter(row => row.approval_status === 'approved' && !row.is_discontinued);
    const name = row => displayName(en ? row?.ingredient_name_en : row?.ingredient_name_vi);
    const reset = () => { setTotal(null); setPreview(null); };
    const update = (index, field, value) => { reset(); setLines(previous => previous.map((line, i) => i === index ? { ...line, [field]: value } : line)); };
    const valid = () => {
        if (!form.current?.reportValidity()) return false;
        if (lines.some(line => !line.ingredient_id)) { onError(tr('selectAllIngredients')); return false; }
        return true;
    };
    const calculate = async () => {
        if (!valid()) return;
        if (receipt) { setTotal(sumAmounts(lines.map(line => lineAmount(line.quantity, line.unit_price)))); return; }
        setCalculating(true);
        try {
            const { data } = await api.post('/admin/stocks/documents/preview', { reason, items: lines.map(line => ({ ingredient_id: line.ingredient_id, quantity: line.quantity, quantity_basis: 'purchase' })) });
            if (data.items.some(line => Number(line.shortage) > 0)) { onError(data.items.filter(line => Number(line.shortage) > 0).map(line => t('inventory.issueShortageDetail', {code: line.ingredient_code, reason: tr(reason), requested: lines[data.items.indexOf(line)].quantity, available: (Number(lines[data.items.indexOf(line)].quantity) - Number(line.shortage)).toFixed(3), unit: tr(`units.${line.unit}`)})).join('\n')); setPreview(data.items); return; }
            setPreview(data.items);
            setTotal(data.total ?? tr('unknownCost'));
        } catch (error) { onError(error.response?.data?.message || tr('failed')); }
        finally { setCalculating(false); }
    };
    const rendered = lines.map((line, index) => ({ ...line, sourceIndex: index }));
    const save = confirm => { if (valid()) onSave(confirm); };
    return <Modal isOpen={Boolean(kind)} title={tr(receipt ? 'receipt' : 'issue')} dialogLabel={tr(receipt ? 'receipt' : 'issue')} className="inventory-document-modal max-w-[96vw]" onClose={onClose} onConfirm={() => save(true)} confirmText={tr('confirm')} cancelText={tr('close')} confirmDisabled={busy || calculating} showHeaderClose footerStart={<button className="inventory-primary-button" type="button" disabled={busy} onClick={() => save(false)}>{tr('saveDraft')}</button>}>
        <form ref={form} className="inventory-form" onSubmit={e => { e.preventDefault(); save(true); }}>
            <p className="inventory-form-note">{tr(receipt ? 'receiptHint' : 'issueHint')}</p>
            <div className="inventory-entry-scroll">
                <table className="inventory-entry-table"><colgroup>{(receipt ? [4,18,8,13,11,6,10,10,10,10] : [4,18,9,14,7,12,12,12,12]).map((width, index) => <col key={index} style={{width:`${width}%`}} />)}</colgroup><thead><tr>
                    <th rowSpan={2}>{tr('serial')}</th><th rowSpan={2}>{tr('ingredientColumn')}</th><th rowSpan={2}>{tr('ingredientCode')}</th><th rowSpan={2}>{tr(receipt ? 'receiptLot' : 'issueLot')}</th>
                    {receipt && <th rowSpan={2}>{tr('expiry')}</th>}<th rowSpan={2}>{tr('purchase_unit')}</th><th colSpan={2}>{tr('quantityColumn')}</th><th rowSpan={2}>{tr('priceColumn')} ({tr('currency')})</th><th rowSpan={2}>{tr('amountColumn')} ({tr('currency')})</th>
                </tr><tr><th>{tr('perDocument')}</th><th>{tr(receipt ? 'actualReceipt' : 'actualIssue')}</th></tr></thead><tbody>
                    {rendered.map((line, index) => {
                        const ingredient = rows.find(row => String(row.ingredient_id) === String(line.ingredient_id));
                        const allocation = preview?.[line.sourceIndex];
                        return <tr key={`${line.sourceIndex}-${index}`} className={selected === line.sourceIndex ? 'inventory-selected-row' : ''} onClick={() => setSelected(line.sourceIndex)}>
                            <td>{index + 1}</td><td className="inventory-name-cell">{line.preview ? name(ingredient) : <IngredientPicker rows={eligible} value={line.ingredient_id} onChange={value => update(line.sourceIndex, 'ingredient_id', value)} />}</td>
                            <td><output>{ingredient?.ingredient_code || '—'}</output></td><td><output>{ingredient ? (receipt ? lotCodes[line.sourceIndex] || '—' : allocation?.allocations.map(lot => lot.batch_code).join('\n') || '—') : '—'}</output></td>
                            {receipt && <td><input aria-label={t('inventory.expiry')} required type="date" value={line.expiry_date || ''} onChange={e => update(line.sourceIndex, 'expiry_date', e.target.value)} /></td>}
                            <td><output>{ingredient ? tr(`units.${ingredient.purchase_unit}`) : '—'}</output></td>
                            <td>{line.preview ? (line.document_quantity || '') : <input aria-label={t('inventory.perDocument')} type="number" inputMode="decimal" min="0" step="any" value={line.document_quantity || ''} onChange={e => update(line.sourceIndex, 'document_quantity', e.target.value)} />}</td>
                            <td>{line.preview ? line.quantity : <input aria-label={t(receipt ? 'inventory.actualReceipt' : 'inventory.actualIssue')} required type="number" inputMode="decimal" min="0.000000001" max="999999999" step="any" value={line.quantity || ''} onChange={e => update(line.sourceIndex, 'quantity', e.target.value)} />}</td>
                            <td>{receipt ? <div className="inventory-price-input"><input aria-label={t('inventory.priceColumn')} required type="number" min="0" max="999999999" step="0.000001" value={line.unit_price || ''} onChange={e => update(line.sourceIndex, 'unit_price', e.target.value)} /><small>{tr('currency')}/{ingredient ? tr(`units.${ingredient.purchase_unit}`) : '—'}</small></div> : <output>{allocation?.allocations.map(lot => lot.unit_price === null ? tr('unknownCost') : inventoryMoney(lot.unit_price, en, tr(`units.${lot.unit}`))).join('\n') || '—'}</output>}</td>
                            <td><output>{inventoryMoney(receipt ? lineAmount(line.quantity, line.unit_price) : Number(line.quantity) > 0 ? (allocation?.amount ?? '—') : '—', en)}</output></td>
                        </tr>;
                    })}
                    {total !== null && <tr className="inventory-total-row"><th colSpan={receipt ? 9 : 8}>{tr('grandTotal')}</th><td>{inventoryMoney(total, en)}</td></tr>}
                </tbody></table>
            </div>
            <div className="inventory-table-actions">
                <button type="button" onClick={() => { reset(); setLines([...lines, emptyInventoryLine()]); setSelected(lines.length); }}>{tr('addLine')}</button>
                <button type="button" disabled={lines.length <= 1} onClick={() => { reset(); setLines(lines.filter((_, index) => index !== selected)); setSelected(0); }}>{tr('remove')}</button>
                <button type="button" disabled={calculating} onClick={calculate}>{tr('calculateTotal')}</button>
            </div>
            {!receipt && <label className="inventory-issue-reason">{tr('issueReason')}<select required value={reason} onChange={e => { reset(); setReason(e.target.value); }}><option value="">—</option>{['waste_damage', 'waste_expired', 'internal_use', 'supplier_return'].map(value => <option key={value} value={value}>{tr(value)}</option>)}</select></label>}
            <p className="inventory-form-note inventory-save-note">{tr('confirmNotice')}</p>
        </form>
    </Modal>;
}
