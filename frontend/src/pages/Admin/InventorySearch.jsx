import React, {useEffect, useId, useState} from 'react';
import {useTranslation} from 'react-i18next';
import api from '../../services/api';
import {displayName, ingredientCodeMatches} from './inventoryUtils';

export function IngredientSearch({rows, onApply, onReset, nameOnly = false, busy = false, dishes = null}) {
    const {t, i18n} = useTranslation();
    const [mode, setMode] = useState(nameOnly ? 'name' : '');
    const [value, setValue] = useState('');
    const [open, setOpen] = useState(false);
    const [hasSearched, setHasSearched] = useState(false);
    const id = useId();
    const source = mode === 'dish' ? (dishes || []) : rows;
    const name = row => mode === 'dish' ? displayName(i18n.resolvedLanguage?.startsWith('en') ? row.dish_name_en : row.dish_name) : displayName(i18n.resolvedLanguage?.startsWith('en') ? row.ingredient_name_en : row.ingredient_name_vi);
    const query = value.trim().toLocaleLowerCase();
    const ready = (mode === 'code' ? Boolean(value) : Boolean(query) && (/\s/.test(value.trimStart()) || source.some(row => name(row).toLocaleLowerCase().split(/\s+/).includes(query))));
    const suggestions = ready ? source.filter(row => mode === 'code' ? ingredientCodeMatches(row.ingredient_code, value) : name(row).toLocaleLowerCase().includes(query)).slice(0, 20) : [];
    return <form className="inventory-search-bar" onSubmit={event => {event.preventDefault(); if (!mode || !value.trim() || busy) return; setOpen(false); setHasSearched(true); onApply({mode, value: value.trim()});}}>
        {!nameOnly && <select aria-label={t('inventory.searchMode')} value={mode} onChange={event => {setMode(event.target.value); setValue(''); setOpen(false);}}><option value="">{t('inventory.searchMode')}</option><option value="code">{t('inventory.ingredientCode')}</option><option value="name">{t('inventory.ingredientColumn')}</option>{dishes !== null && <option value="dish">{t('inventory.filterDishName')}</option>}</select>}
        {mode && <><div className="inventory-search-query"><div className={mode === 'code' ? 'inventory-ingredient-code-fields' : ''}>{mode === 'code' && <span>NL-</span>}<input role="combobox" placeholder={nameOnly ? t('inventory.typeIngredient') : undefined} aria-label={t(mode === 'code' ? 'inventory.ingredientCode' : mode === 'dish' ? 'inventory.filterDishName' : 'inventory.ingredientColumn')} aria-expanded={open && ready} aria-controls={id} autoComplete="off" inputMode={mode === 'code' ? 'numeric' : 'text'} value={value} onFocus={() => setOpen(true)} onBlur={() => setTimeout(() => setOpen(false), 120)} onChange={event => {setValue(mode === 'code' ? event.target.value.replace(/\D/g, '').slice(0, 12) : event.target.value); setOpen(true);}} onKeyDown={event => {if(event.key === 'Escape') setOpen(false);}} /></div>
            {open && ready && <div className="inventory-picker-results" role="listbox" id={id}>{suggestions.length ? suggestions.map(row => <button type="button" role="option" aria-selected={false} key={mode === 'dish' ? row.dish_id : row.ingredient_id} onMouseDown={event => event.preventDefault()} onClick={() => {setValue(mode === 'code' ? row.ingredient_code.replace(/^NL-/, '') : name(row)); setOpen(false);}}>{name(row)}{mode !== 'dish' && <small>{row.ingredient_code}</small>}</button>) : <p>{t('inventory.empty')}</p>}</div>}
        </div><button type="submit" disabled={busy}>{t(busy ? 'inventory.loading' : 'inventory.find')}</button></>}
        {hasSearched && <button type="button" onClick={() => {setMode(nameOnly ? 'name' : ''); setValue(''); setOpen(false); setHasSearched(false); onReset();}}>{t('inventory.resetSearch')}</button>}
    </form>;
}

export function DocumentSearch({onApply, onReset, onError}) {
    const {t} = useTranslation();
    const [kind, setKind] = useState('');
    const [date, setDate] = useState('');
    const [sequence, setSequence] = useState('');
    const [codes, setCodes] = useState([]);
    const [loading, setLoading] = useState(false);
    const [open, setOpen] = useState(false);
    const [hasSearched, setHasSearched] = useState(false);
    const id = useId();
    useEffect(() => {
        if (!kind) { setLoading(false); return; }
        let active = true;
        setLoading(true);
        const timer = setTimeout(async () => {
            try {
                const {data} = await api.get('/admin/stocks/documents', {params: {kind, code_date: date, code_sequence: sequence, suggest: 1}});
                if (active) setCodes(data.codes);
            } catch (error) { if (active) onError(error); }
            finally { if (active) setLoading(false); }
        }, 200);
        return () => {active = false; clearTimeout(timer);};
    }, [kind, date, sequence]);
    return <form className="inventory-search-bar" onSubmit={event => {event.preventDefault(); if (!kind) return; setOpen(false); setHasSearched(true); onApply({kind, code_date: date, code_sequence: sequence});}}>
        <select aria-label={t('inventory.documentKind')} value={kind} onChange={event => {setKind(event.target.value); setDate(''); setSequence(''); setCodes([]); setOpen(false);}}><option value="">{t('inventory.documentKind')}</option><option value="receipt">{t('inventory.receiptDocument')}</option><option value="issue">{t('inventory.issueDocument')}</option></select>
        {kind && <><div className="inventory-search-query inventory-document-code-query" onBlur={event => {if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false);}}><div className="inventory-document-code-fields"><span>{kind === 'receipt' ? 'PN' : 'PX'}</span><span className="inventory-code-separator">-</span>
            <input role="combobox" aria-expanded={open} aria-label={t('inventory.codeDate')} aria-controls={id} autoComplete="off" inputMode="numeric" placeholder={t('inventory.codeDatePlaceholder')} maxLength={8} value={date} onFocus={() => setOpen(true)} onChange={event => {setDate(event.target.value.replace(/\D/g, '').slice(0, 8)); setCodes([]); setLoading(true); setOpen(true);}} />
            <span>-</span><input role="combobox" aria-expanded={open} aria-label={t('inventory.codeSequence')} aria-controls={id} autoComplete="off" inputMode="numeric" placeholder={t('inventory.serial')} maxLength={12} value={sequence} onFocus={() => setOpen(true)} onChange={event => {setSequence(event.target.value.replace(/\D/g, '').slice(0, 12)); setCodes([]); setLoading(true); setOpen(true);}} />
        </div>{open && <div className="inventory-picker-results" role="listbox" id={id}>{loading ? <p>{t('inventory.loading')}</p> : codes.length ? codes.map(code => <button type="button" role="option" aria-selected={false} key={code} onMouseDown={event => event.preventDefault()} onClick={() => {const match = /^(PN|PX)-(\d{8})-(\d+)$/.exec(code); if (match) {setDate(match[2]); setSequence(match[3]);} setOpen(false);}}>{code}</button>) : <p>{t('inventory.empty')}</p>}</div>}</div><button type="submit">{t('inventory.find')}</button></>}
        {hasSearched && <button type="button" onClick={() => {setKind(''); setDate(''); setSequence(''); setCodes([]); setOpen(false); setLoading(false); setHasSearched(false); onReset();}}>{t('inventory.resetSearch')}</button>}
    </form>;
}
