import React, { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Modal } from '../../components/Shared';
import { displayName } from './inventoryUtils';
import api from '../../services/api';

const fixedFactors = { g: '1', kg: '1000', ml: '1', l: '1000' };
const groups = ['protein', 'starch', 'noodles', 'mushroom', 'other'];
export default function InventoryCatalogEditor({ editor, setEditor, onSave, onError, busy }) {
    const { t } = useTranslation();
    const tr = key => t(`inventory.${key}`);
    const form = useRef(null);
    const reviewId = useId();
    const [review, setReview] = useState({status: 'idle', source: '', message: ''});
    const [retry, setRetry] = useState(0);
    const source = displayName(String(editor?.ingredient_name_vi || '').trim().replace(/\s+/g, ' '));
    useEffect(() => {
        if (!editor) return;
        let active = true;
        const controller = new AbortController();
        setReview({status: source ? 'pending' : 'idle', source, message: ''});
        setEditor(previous => previous ? {...previous, ingredient_name: ''} : previous);
        if (!source) return () => { active = false; controller.abort(); };
        const timer = setTimeout(async () => {
            try {
                const {data} = await api.post('/admin/stocks/catalog/review-name', {ingredient_name_vi: source}, {signal: controller.signal, timeout: 30000});
                if (!active) return;
                setReview({status: data.valid ? 'valid' : 'invalid', source, message: data.message || ''});
                setEditor(previous => previous && displayName(String(previous.ingredient_name_vi || '').trim().replace(/\s+/g, ' ')) === source ? {...previous, ingredient_name: data.valid ? data.name_en : ''} : previous);
            } catch (error) {
                if (active) setReview({status: 'error', source, message: error.response?.data?.message || tr('nameReviewUnavailable')});
            }
        }, 900);
        return () => {active = false; clearTimeout(timer); controller.abort();};
    }, [source, editor?.ingredient_id, Boolean(editor), retry]);
    const close = () => setEditor(null);
    const change = (key, value) => setEditor(previous => ({ ...previous, [key]: value }));
    const units = editor?.stock_kind === 'liquid' ? ['ml', 'l', 'bottle', 'bag', 'carton'] : ['g', 'kg', 'bottle', 'bag', 'carton'];
    const locked = Boolean(editor?.ingredient_id && editor?.settings_locked);
    return <Modal isOpen={Boolean(editor)} title={tr(editor?.ingredient_id ? 'edit' : 'create')} onClose={close} onConfirm={() => form.current?.requestSubmit()} confirmText={tr('save')} cancelText={tr('close')} confirmDisabled={busy || (Boolean(source) && (review.status === 'pending' || review.source !== source))} showHeaderClose className="inventory-catalog-modal max-w-3xl">
        {editor && <form ref={form} onSubmit={e => { e.preventDefault(); if (review.status !== 'valid' || review.source !== source || !editor.ingredient_name) {onError(review.message || tr('nameReviewRequired')); return;} onSave(); }} className="inventory-form inventory-catalog-editor">
            <div className="inventory-form-grid">
                <label>{tr('ingredientCode')}<input readOnly value={editor.ingredient_code || tr('autoCode')} /></label>
                <label>{tr('ingredient_name_vi')}<input required maxLength={255} value={editor.ingredient_name_vi || ''} aria-describedby={reviewId} aria-invalid={review.status === 'invalid'} onChange={e => setEditor(previous => ({...previous, ingredient_name_vi: e.target.value, ingredient_name: ''}))} onBlur={e => change('ingredient_name_vi', displayName(e.target.value))} /></label>
                <label>{tr('ingredient_name')}<input readOnly maxLength={255} value={editor.ingredient_name || ''} placeholder={t('inventory.nameEnglishAuto')} aria-describedby={reviewId} /></label>
                <div id={reviewId} className={`inventory-name-review inventory-name-review-${review.status}`} role="status" aria-live="polite">{review.status === 'pending' ? tr('nameReviewPending') : review.status === 'valid' ? tr('nameReviewValid') : review.message || tr('nameReviewHint')}{review.status === 'error' && <button type="button" onClick={() => setRetry(value => value + 1)}>{tr('nameReviewRetry')}</button>}</div>
                <label>{tr('ingredient_group')}<select required value={editor.ingredient_group || 'other'} onChange={e => change('ingredient_group', e.target.value)}>{groups.map(group => <option key={group} value={group}>{tr(`groups.${group}`)}</option>)}</select></label>
                <label>{tr('stockUnitLabel')}<input readOnly value={editor.stock_kind === 'liquid' ? 'ml' : 'g'} /></label>
                <label>{tr('purchase_unit')}<select required value={editor.purchase_unit || ''} onChange={e => setEditor(previous => ({ ...previous, purchase_unit: e.target.value, purchase_to_stock_factor: fixedFactors[e.target.value] || '' }))}><option value="">—</option>{units.map(unit => <option key={unit} value={unit}>{tr(`units.${unit}`)}</option>)}</select></label>
                <label>{tr('purchase_to_stock_factor')}<input required readOnly={Boolean(fixedFactors[editor.purchase_unit])} type="number" min="0.0001" step="0.0001" value={fixedFactors[editor.purchase_unit] || editor.purchase_to_stock_factor || ''} onChange={e => change('purchase_to_stock_factor', e.target.value)} /></label>
                <label>{tr('ingredientPrice')} ({tr('currency')}/{tr(`units.${editor.purchase_unit}`)})<input required type="number" min="0.0001" max="999999999999" step="0.0001" value={editor.ingredient_price ?? ''} onChange={e => change('ingredient_price', e.target.value)} /></label>
                <label>{tr('minimum_stock')} ({editor.stock_kind === 'liquid' ? 'ml' : 'g'})<input required type="number" min="0" max="999999999" step="0.001" value={editor.minimum_stock ?? '0'} onChange={e => change('minimum_stock', e.target.value)} /></label>
                <label>{tr('expiry_warning_days')}<input required type="number" min="1" max="3650" step="1" value={editor.expiry_warning_days || 30} onChange={e => change('expiry_warning_days', e.target.value)} /></label>
                <fieldset><legend>{tr('stock_kind')}</legend><div className="inventory-radio-row">{['solid', 'liquid'].map(kind => <label key={kind}><input type="radio" name="stock_kind" disabled={locked} checked={editor.stock_kind === kind} onChange={() => setEditor(previous => ({ ...previous, stock_kind: kind, quantity_unit: kind === 'solid' ? 'g' : 'ml', purchase_unit: kind === 'solid' ? 'kg' : 'l', purchase_to_stock_factor: '1000' }))} />{tr(kind)}</label>)}</div></fieldset>
                <fieldset><legend>{tr('preparation_basis')}</legend><div className="inventory-radio-row">{['input_weight', 'edible_weight'].map(basis => <label key={basis}><input type="radio" name="preparation_basis" disabled={locked} checked={editor.preparation_basis === basis} onChange={() => change('preparation_basis', basis)} />{tr(basis)}</label>)}</div></fieldset>
                {editor.preparation_basis === 'edible_weight' && <label>{tr('yield_percent')}<input required readOnly={locked} type="number" min="0.001" max="100" step="0.001" value={editor.yield_percent || ''} onChange={e => change('yield_percent', e.target.value)} /></label>}
            </div>
            <p className="inventory-form-note inventory-save-note">{tr('noMutation')}</p>
        </form>}
    </Modal>;
}
