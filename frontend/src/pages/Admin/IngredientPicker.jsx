import React, { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { displayName } from './inventoryUtils';

export default function IngredientPicker({ rows, value, onChange }) {
    const { t, i18n } = useTranslation();
    const id = useId();
    const [query, setQuery] = useState(null);
    const [open, setOpen] = useState(false);
    const en = i18n.resolvedLanguage?.startsWith('en');
    const name = row => displayName(en ? row.ingredient_name_en : row.ingredient_name_vi);
    const selected = rows.find(row => String(row.ingredient_id) === String(value));
    const input = query ?? (selected ? name(selected) : '');
    const normalized = input.trim().toLocaleLowerCase();
    // One complete token (space) or an exact first word starts search; subsequent letters refine it.
    const ready = /\s/.test(input.trimStart()) || rows.some(row => name(row).split(/\s+/)[0].toLocaleLowerCase() === normalized);
    const matches = ready ? rows.filter(row => name(row).toLocaleLowerCase().includes(normalized)).slice(0, 30) : [];
    return <div className="inventory-picker">
        <input role="combobox" aria-label={t('inventory.choose')} aria-expanded={open} aria-controls={id} autoComplete="off" placeholder={t('inventory.typeIngredient')} value={input} onFocus={() => setOpen(true)} onBlur={() => setTimeout(() => setOpen(false), 120)} onChange={e => { setQuery(e.target.value); setOpen(true); onChange(''); }} onKeyDown={e => { if (e.key === 'Escape') setOpen(false); if (e.key === 'Enter' && open && matches.length) { e.preventDefault(); onChange(String(matches[0].ingredient_id)); setQuery(null); setOpen(false); } }} />
        {open && ready && <div id={id} role="listbox" className="inventory-picker-results">{!matches.length ? <p>{t('inventory.empty')}</p> : matches.map(row => <button role="option" aria-selected={String(row.ingredient_id) === String(value)} type="button" key={row.ingredient_id} onMouseDown={e => e.preventDefault()} onClick={() => { onChange(String(row.ingredient_id)); setQuery(null); setOpen(false); }}>{name(row)} <small>{row.ingredient_code}</small></button>)}</div>}
    </div>;
}
